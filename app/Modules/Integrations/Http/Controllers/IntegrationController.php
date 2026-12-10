<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Core\Auth\PermissionRegistry;
use App\Core\Support\Phone;
use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\TenantIntegration;
use App\Modules\Documents\Services\DocumentService;
use App\Modules\Gym\Models\Member;
use App\Modules\Integrations\Services\IntegrationHub;
use App\Modules\Inventory\Services\ShopSettings;
use App\Modules\Messaging\Gateways\MetaCloudGateway;
use App\Modules\Messaging\Http\Controllers\WhatsAppWebhookController;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Models\WebhookEvent;
use App\Modules\Messaging\Models\WhatsAppContact;
use App\Modules\Messaging\Services\TemplateCatalog;
use App\Modules\Payments\Http\Controllers\PaymentLinkController;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\PaymentWebhookEvent;
use App\Modules\Payments\Paymob\PaymobClient;
use App\Modules\Payments\Paymob\PaymobMethods;
use App\Modules\Payments\Services\OnlinePaymentService;
use App\Modules\Payments\Services\PaymentLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «التطبيقات التكاملية»: three cards, each opening its own settings. Paymob and WhatsApp keys are write-only — the
 * screens learn which fields are filled, never a value, and a blank field keeps what is stored. Changing a key or
 * the mode drops the earlier verification: the club tests the new keys before the card says «connected».
 */
class IntegrationController extends Controller
{
    private const SECRETS = [
        // Meta: the system user's token and the ids; 360dialog: its API key (and the number's id, to route webhooks).
        'whatsapp' => ['access_token', 'phone_number_id', 'business_account_id', 'api_key'],
        // api_key: only for links made inside Paymob (QuickLinks); the checkout needs none of it.
        'paymob' => ['secret_key', 'public_key', 'hmac_secret', 'integration_ids', 'api_key'],
    ];

    /** What each payment channel is called on the Paymob screen. */
    private const CHANNELS = ['portal' => 'بوابة المشتركين', 'website' => 'الاشتراك من الموقع', 'whatsapp' => 'رابط دفع فاتورة', 'shop' => 'متجر الموقع'];

    private const WEBHOOK_OUTCOMES = [
        'processed' => 'سُجّلت الدفعة', 'duplicate' => 'مكرر — لم يُسجَّل مرة أخرى', 'failed_payment' => 'دفع مرفوض من البنك',
        'amount_mismatch' => 'المبلغ لا يطابق — لم يُسجَّل، وفُتحت مراجعة على الفاتورة', 'pending' => 'قيد التنفيذ لدى البنك — بانتظار النتيجة', 'rejected_signature' => 'توقيع غير صحيح — رُفض', 'unknown_intent' => 'عملية غير معروفة',
        'ignored_refund' => 'رد أو إلغاء من Paymob — لم يُسجَّل دفعة', 'order_mismatch' => 'رقم الطلب لا يطابق — لم يُسجَّل',
        'error' => 'لم تُسجَّل الدفعة (خطأ عند تسجيلها) — تُسجَّل إن أُعيد الإشعار، وإلا تُطابق من لوحة Paymob',
        'recorded_with_error' => 'سُجّلت الدفعة — وتعذّرت خطوة بعدها (في سجل الأخطاء)',
        'integration_mismatch' => 'عبر تكامل غير مضبوط لدى النادي — لم يُسجَّل',
        'authorized_only' => 'تفويض فقط ولم يُحصَّل المبلغ — لم يُسجَّل',
        'order_unverified' => 'نية دفع بلا رقم طلب من Paymob يُتحقق به — لم يُسجَّل',
        'transaction_elsewhere' => 'العملية مسجّلة لدفعة أخرى — لم يُسجَّل',
        'test_payment' => 'دفعة اختبار على نظام الإنتاج — لم تُسجَّل ولم يتغير شيء',
        'environment_unverified' => 'نية دفع من قبل تمييز الاختبار من الحقيقي — لم تُسجَّل، تُراجع من لوحة Paymob',
        'held_for_review' => 'دفعة مؤكدة سُجّلت ومحجوزة للمراجعة — لم تُطبَّق على الفاتورة ولم يُفعَّل شيء',
    ];

    /**
     * Paymob settings that decide how a callback is read: not changed while a checkout's money may still arrive. Both
     * keys are in it, as PaymobClient::live() reads both: a test public key put in under an open live checkout would
     * turn its real money into «test».
     */
    private const CALLBACK_SETTINGS = ['secret_key', 'public_key', 'hmac_secret', 'integration_ids', 'method_card', 'method_omannet', 'method_apple_pay'];

    public function __construct(private readonly IntegrationHub $hub, private readonly TenantContext $tenants) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->can('integrations.manage') || $user->can('devices.manage'), 403);

        return Inertia::render('Integrations/Index', ['cards' => $this->hub->cards($user)]);
    }

    public function paymob(): Response
    {
        $tenant = $this->tenants->require();
        $row = TenantIntegration::where('provider', TenantIntegration::PAYMOB)->first();
        $ready = PaymobClient::takesPayments($row); // what the club's channels really do: a test account takes nothing on production
        $shop = PermissionRegistry::moduleEnabled('sales') ? ShopSettings::of($tenant) : null;

        return Inertia::render('Integrations/Paymob', [
            'integration' => $this->form('paymob', $row),
            'status' => $this->hub->paymob($row),
            'warning' => $row ? PaymobClient::modeMismatch($row) : null,
            // The settings read without a call to Paymob; the connection test (an intention) only after confirming.
            'review' => PaymobClient::settingsReview($row),
            // Each method's state and whether a number is saved for it — never the number: it is kept with the keys.
            'methods' => PaymobMethods::states($row),
            // Pay links: the club's own invoice links (/pay/{token}) through the checkout; Paymob QuickLink is not used.
            // Made and followed on the finance screen («المالية ← روابط الدفع») and each invoice's page, never here (owner,
            // 2026-11-21: this page is Paymob's settings, its check and the latest links). The way there and the latest
            // links only for who holds payments.links — no option a member of staff cannot use.
            'links' => ['on' => $ready, 'reason' => PaymobClient::unavailableReason($row),
                'manage_route' => request()->user()?->can('payments.links') ? 'club.payment-links.index' : null,
                'recent' => request()->user()?->can('payments.links') ? $this->recentLinks() : null],
            'checks' => [
                ['label' => 'المفاتيح الثلاثة مُدخلة ورقم ربط واحد على الأقل', 'ok' => $row !== null && array_filter(PaymobClient::REQUIRED, fn ($k) => $row->credential($k) === null) === [] && PaymobClient::checkoutIds($row) !== [], 'at' => null],
                ['label' => 'قبلت Paymob المفتاح السري وأرقام الربط', 'ok' => $row?->verified_at !== null && ! $row->failing(), 'at' => $row?->verified_at?->format('Y-m-d H:i')],
                ['label' => 'وصل إشعار دفع موقّع (يثبت HMAC secret)', 'ok' => $row?->last_webhook_at !== null, 'at' => $row?->last_webhook_at?->format('Y-m-d H:i')],
            ],
            'usage' => [
                ['label' => 'تجديد الاشتراكات والباقات من بوابة المشتركين', 'on' => $ready],
                ['label' => 'الاشتراك الجديد من موقع النادي', 'on' => $ready && (bool) $tenant->setting('member_signup_enabled', true)],
                ['label' => 'دفع فواتير النادي برابط الفاتورة', 'on' => $ready],
                ['label' => 'طلبات متجر الموقع الإلكتروني', 'on' => $ready && $shop !== null && $shop['shop_enabled'] && $shop['online_payment_enabled'], 'route' => $shop !== null && request()->user()?->can('settings.manage') ? 'club.settings.sales' : null],
            ],
            'intents' => PaymentIntent::with('invoice:id,number')->latest('id')->limit(15)->get()->map(fn (PaymentIntent $i) => [
                'id' => $i->id,
                'reference' => $i->reference,
                'invoice' => $i->invoice?->number,
                'channel' => self::CHANNELS[$i->channel] ?? $i->channel,
                'amount' => $i->amount,
                'currency' => $i->currency,
                'status' => $i->displayStatus(),
                'failure' => $i->failure_reason,
                'at' => $i->created_at->format('Y-m-d H:i'),
            ]),
            // Callbacks are logged before the club is known; only this club's are listed, and never their payload.
            'events' => PaymentWebhookEvent::where('tenant_id', $tenant->id)->where('provider', 'paymob')->latest('id')->limit(15)
                ->get(['id', 'reference', 'signature_valid', 'outcome', 'created_at'])
                ->map(fn (PaymentWebhookEvent $e) => [
                    'id' => $e->id, 'reference' => $e->reference, 'valid' => $e->signature_valid,
                    'outcome' => self::WEBHOOK_OUTCOMES[$e->outcome] ?? $e->outcome, 'ok' => in_array($e->outcome, ['processed', 'duplicate', 'ignored_refund', 'recorded_with_error'], true),
                    'at' => $e->created_at->format('Y-m-d H:i'),
                ]),
            'endpoints' => [
                'webhook' => route('webhooks.paymob'),
                'return' => route('site.pay.return', ['club' => $tenant->slug, 'reference' => 'REFERENCE']),
            ],
            'currency' => $tenant->currency,
        ]);
    }

    /**
     * Each method's own integration id — cards, OmanNet (when Paymob gave it an integration of its own), Apple Pay — sent
     * to every checkout and accepted on callbacks. Kept with the keys (encrypted, never sent back): a blank field keeps
     * what is stored, «clear» removes it. Like the keys, not changed while a checkout's money may still arrive, and a
     * change drops the earlier connection check.
     */
    public function paymobMethods(Request $request): RedirectResponse
    {
        $row = TenantIntegration::where('provider', TenantIntegration::PAYMOB)->first();
        if (! $row) {
            return back()->with('error', 'احفظ المفاتيح أولًا.');
        }
        $methods = array_keys(PaymobClient::METHOD_KEYS);
        $data = $request->validate(array_fill_keys($methods, ['nullable', 'string', 'max:32', 'regex:/^\d+$/', 'not_regex:/^0+$/']) + [
            'clear' => ['array'], 'clear.*' => ['in:'.implode(',', $methods)],
        ], ['*.regex' => 'رقم الربط أرقام فقط، كما يظهر في لوحة Paymob.', '*.not_regex' => 'رقم الربط لا يكون صفرًا.']);

        $credentials = $row->credentials ?? [];
        foreach (PaymobClient::METHOD_KEYS as $method => $key) {
            $value = trim((string) ($data[$method] ?? ''));
            if (in_array($method, $data['clear'] ?? [], true)) {
                unset($credentials[$key]);
            } elseif ($value !== '') {
                $credentials[$key] = (string) (int) $value;
            }
        }
        $saved = array_filter(array_map(fn ($key) => $credentials[$key] ?? null, PaymobClient::METHOD_KEYS));
        if (count($saved) !== count(array_unique($saved))) {
            return back()->with('error', 'لكل وسيلة رقم تكامل مختلف في لوحة Paymob. لم يُحفظ شيء.');
        }
        $changed = array_filter(PaymobClient::METHOD_KEYS, fn ($key) => ($credentials[$key] ?? null) !== ($row->credentials[$key] ?? null)) !== [];
        if (! $changed) {
            return back()->with('success', 'لا تغيير.');
        }
        if (($open = app(OnlinePaymentService::class)->openCheckouts()) > 0) {
            return back()->with('error', 'توجد '.$open.' عملية دفع إلكتروني مفتوحة قد يصل مبلغها: لا تُغيَّر أرقام الربط حتى تنتهي، وبعد '.OnlinePaymentService::LATE_CALLBACK_MINUTES.' دقيقة من انتهائها. لم يُحفظ شيء.');
        }
        // New numbers are unproven: the club tests them before any method reads «checked».
        $row->forceFill(['credentials' => $credentials, 'verified_at' => null, 'last_error' => null, 'last_error_at' => null])->save();

        return back()->with('success', 'تم حفظ أرقام الربط. اضغط «اختبار الاتصال» للتحقق منها.');
    }

    public function whatsapp(): Response
    {
        $row = TenantIntegration::where('provider', TenantIntegration::WHATSAPP)->first();
        TemplateCatalog::seedDefaults();
        $templates = MessageTemplate::get(['key', 'status', 'is_active'])->keyBy('key');
        $tpl = fn (array $keys) => array_map(fn ($key) => [
            'key' => $key,
            'label' => TemplateCatalog::EVENTS[$key]['label'] ?? $key,
            'state' => ! $templates->has($key) ? 'missing' : ($templates[$key]->isUsable() ? 'approved' : ($templates[$key]->is_active ? $templates[$key]->status : 'inactive')),
        ], $keys);
        $tenant = $this->tenants->require();
        $since = now()->subDays(30);

        return Inertia::render('Integrations/WhatsApp', [
            'integration' => $this->form('whatsapp', $row),
            'status' => $this->hub->whatsapp($row),
            'number' => $row ? array_filter(['verified_name' => $row->option('verified_name'), 'display_phone' => $row->option('display_phone'), 'quality_rating' => $row->option('quality_rating')]) : [],
            'platform' => [
                'driver' => config('services.whatsapp.driver'),
                'app_secret' => (bool) config('services.whatsapp.app_secret'),
                'verify_token' => (bool) config('services.whatsapp.verify_token'),
                'last_webhook_at' => $row?->last_webhook_at?->format('Y-m-d H:i'),
            ],
            'endpoints' => ['webhook' => route('webhooks.whatsapp'), 'webhook_360' => route('webhooks.whatsapp.d360'), 'token_header' => WhatsAppWebhookController::TOKEN_HEADER],
            'vendors' => MetaCloudGateway::VENDORS,
            'coexistence' => [
                'state' => $row?->option('coexistence'),
                'platform_type' => $row?->option('platform_type'),
                'connection' => $row?->option('connection_state'),
                'disconnected_reason' => $row?->option('disconnected_reason'),
                // What the webhook must be subscribed to on the app (Meta) or the number (360dialog).
                'fields' => ['messages', 'smb_message_echoes', 'history', 'smb_app_state_sync', 'account_update'],
                'webhook_token' => (bool) $row?->credential('webhook_token'),
            ],
            'imports' => [
                'history' => (bool) $row?->option('import_history'),
                'contacts' => (bool) $row?->option('import_contacts'),
                'history_state' => $row?->option('history_state'),
                'history_note' => $row?->option('history_note'),
                'history_progress' => $row?->option('history_progress'),
                'history_requested_at' => $row?->option('history_requested_at'),
                'contacts_requested_at' => $row?->option('contacts_requested_at'),
                'contacts_count' => WhatsAppContact::whereNull('removed_at')->count(),
            ],
            'webhooks' => [
                'last_7_days' => WebhookEvent::where('tenant_id', $tenant->id)->where('created_at', '>=', now()->subDays(7))
                    ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
                'failures' => WebhookEvent::where('tenant_id', $tenant->id)->where('status', WebhookEvent::FAILED)->latest('id')->limit(10)
                    ->get(['id', 'fields', 'error', 'attempts', 'created_at'])->map(fn ($e) => ['id' => $e->id, 'fields' => $e->fields, 'error' => $e->error, 'attempts' => $e->attempts, 'at' => $e->created_at->format('Y-m-d H:i')]),
            ],
            'canManage' => request()->user()->can('whatsapp.settings'),
            'features' => [
                ['key' => 'inbox', 'label' => 'محادثات المشتركين', 'detail' => 'رسائل المشتركين تصل صندوق المحادثات، والرد الحر مسموح خلال 24 ساعة من آخر رسالة للمشترك فقط.', 'route' => 'club.whatsapp.index', 'templates' => []],
                ['key' => 'renewals', 'label' => 'تجديد الاشتراكات', 'detail' => 'تذكير قبل انتهاء الاشتراك بـ '.implode(' و', (array) $tenant->setting('expiry_reminder_days', [])).' أيام، ومتابعة بعد الانتهاء، وتأكيد التجديد.', 'route' => 'club.settings.notifications', 'templates' => $tpl(['membership_expiring', 'membership_expired', 'membership_followup', 'membership_renewed'])],
                ['key' => 'classes', 'label' => 'تذكير الحصص', 'detail' => ((int) $tenant->setting('class_reminder_hours', 0)) > 0 ? 'تذكير قبل الحصة المحجوزة بـ '.(int) $tenant->setting('class_reminder_hours').' ساعات، وتأكيد الحجز، وإشعار تعديل الحصة.' : 'تذكير الحصص متوقف. فعّله من إعدادات الإشعارات.', 'route' => 'club.settings.notifications', 'templates' => $tpl(['class_reminder', 'booking_confirmed', 'class_changed'])],
                ['key' => 'pt', 'label' => 'التدريب الشخصي والتغذية', 'detail' => 'تأكيد تفعيل الباقة، وتأكيد موعد الجلسة مع المدربة أو الأخصائية وتذكيرها وإلغاؤها. التذكير بساعات «تذكير الحصص».', 'route' => 'club.automation.index', 'templates' => $tpl(['pt_package_activated', 'pt_session_booked', 'pt_session_reminder', 'pt_session_cancelled'])],
                ['key' => 'shop', 'label' => 'طلبات المتجر', 'detail' => 'رسالة «طلبكِ جاهز للاستلام» لصاحبة الطلب إن كانت مشتركة.', 'route' => 'club.automation.index', 'templates' => $tpl(['order_ready'])],
                ['key' => 'documents', 'label' => 'تنبيهات المستندات', 'detail' => DocumentService::settings($tenant)['whatsapp'] ? 'تصل الموظف المسؤول عن المستند إن كان مخوّلًا بالاطلاع على المستندات.' : 'إرسال تنبيهات المستندات بواتساب متوقف. فعّله من إعدادات المستندات.', 'route' => 'club.settings.documents', 'templates' => $tpl(['document_expiry'])],
            ],
            'consent' => [
                'members' => Member::count(),
                'whatsapp' => Member::where('whatsapp_opt_in', true)->count(),
                'marketing' => Member::where('marketing_opt_in', true)->whereNull('marketing_opt_out_at')->count(),
            ],
            'stats' => Message::where('direction', 'outbound')->where('created_at', '>=', $since)
                ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')
                // What the development log driver «sent» never reached WhatsApp.
                ->put('logged', Message::where('direction', 'outbound')->where('created_at', '>=', $since)->where('provider_message_id', 'like', 'log.%')->count()),
            'log' => Message::with('member:id,full_name')->where('direction', 'outbound')->latest('id')->limit(20)->get()->map(fn (Message $m) => [
                'id' => $m->id,
                'to' => $m->member?->full_name ?? ($m->to_phone ? '…'.substr((string) $m->to_phone, -4) : '—'),
                'what' => $m->type === 'template' ? (TemplateCatalog::EVENTS[$m->template_key]['label'] ?? $m->template_name ?? $m->template_key) : 'رد من المحادثات',
                'status' => $m->status,
                'logged' => str_starts_with((string) $m->provider_message_id, 'log.'),
                'error' => $m->error_code,
                'error_message' => $m->error_message,
                'at' => $m->created_at->format('Y-m-d H:i'),
            ]),
        ]);
    }

    public function update(Request $request, string $provider): RedirectResponse
    {
        $keys = self::SECRETS[$provider];
        $data = $request->validate([
            'is_enabled' => ['boolean'],
            'mode' => ['required', 'in:test,live'],
            'credentials' => ['array'],
            'credentials.*' => ['nullable', 'string', 'max:2000'],
            'credentials.integration_ids' => ['nullable', 'string', 'max:200', 'regex:/^[\d\s,]*$/'],
            'display_phone' => ['nullable', 'string', 'max:32', Phone::rule()],
            'vendor' => ['nullable', 'in:'.implode(',', array_keys(MetaCloudGateway::VENDORS))],
        ], ['credentials.integration_ids.regex' => 'أرقام الربط أرقام فقط، مفصولة بفاصلة.']);

        $integration = TenantIntegration::firstOrNew(['provider' => $provider]);
        $credentials = $integration->credentials ?? [];
        $changed = $integration->mode !== $data['mode'] && $provider === 'paymob';

        // Test or live, the keys and the integrations decide how a checkout's callback is read: changing them under a
        // checkout still open would read its money with settings it was not opened with.
        if ($provider === 'paymob' && $integration->exists) {
            $rereads = $changed || array_filter(self::CALLBACK_SETTINGS, function ($key) use ($data, $credentials) {
                $value = trim((string) ($data['credentials'][$key] ?? ''));

                return $value !== '' && ($credentials[$key] ?? null) !== $value;
            }) !== [];
            $open = $rereads ? app(OnlinePaymentService::class)->openCheckouts() : 0;
            if ($open > 0) {
                return back()->with('error', 'توجد '.$open.' عملية دفع إلكتروني مفتوحة قد يصل مبلغها: لا يُغيَّر الوضع (اختبار/حقيقي) ولا المفاتيح ولا HMAC secret ولا أرقام الربط حتى تنتهي، وبعد '.OnlinePaymentService::LATE_CALLBACK_MINUTES.' دقيقة من انتهائها. لم يُحفظ شيء.');
            }
        }
        foreach ($keys as $key) {
            $value = trim((string) ($data['credentials'][$key] ?? ''));
            if ($value !== '' && ($credentials[$key] ?? null) !== $value) {
                $credentials[$key] = $value;
                // A new API key leaves the checkout's keys as proven as they were (it makes links, opens no page).
                $changed = $changed || $key !== 'api_key';
            }
        }

        $settings = array_merge($integration->settings ?? [], ['display_phone' => $data['display_phone'] ?? null]);
        if ($provider === 'whatsapp') {
            $vendor = $data['vendor'] ?? ($integration->settings['vendor'] ?? MetaCloudGateway::VENDOR_META);
            $changed = $changed || ($integration->settings['vendor'] ?? MetaCloudGateway::VENDOR_META) !== $vendor;
            // The account id is not a secret: kept readable too, to route account updates (disconnection) to the club.
            $settings = array_merge($settings, ['vendor' => $vendor, 'waba_id' => $credentials['business_account_id'] ?? null]);
        }
        if ($changed) {
            // New keys are unproven: the club tests them before the card says «connected».
            unset($settings['verified_name'], $settings['quality_rating'], $settings['coexistence'], $settings['platform_type']);
            $integration->forceFill(['verified_at' => null, 'last_error' => null, 'last_error_at' => null]);
        }

        $integration->fill([
            'is_enabled' => $data['is_enabled'] ?? false,
            'mode' => $data['mode'],
            'credentials' => $credentials,
            'settings' => array_filter($settings, fn ($v) => $v !== null && $v !== ''),
            // WhatsApp webhooks are routed to the club by its phone number id.
            'public_identifier' => $provider === 'whatsapp' ? ($credentials['phone_number_id'] ?? null) : null,
        ]);
        // Switched on without the keys, WhatsApp «works» and sends nothing (a campaign said it started): refused, with
        // nothing saved, so the keys typed so far stay in the form.
        if ($provider === 'whatsapp' && $integration->is_enabled && ! MetaCloudGateway::hasKeys($integration)) {
            throw ValidationException::withMessages(['is_enabled' => ($settings['vendor'] ?? null) === MetaCloudGateway::VENDOR_360DIALOG
                ? 'لا يُفعَّل واتساب قبل إدخال API key من 360dialog. أدخله، أو احفظ دون تفعيل.'
                : 'لا يُفعَّل واتساب قبل إدخال Phone number ID وAccess token. أدخلهما، أو احفظ دون تفعيل.']);
        }
        $integration->save();

        return back()->with('success', $changed ? 'تم حفظ الإعدادات. اضغط «اختبار الاتصال» للتحقق من المفاتيح.' : 'تم حفظ الإعدادات.');
    }

    /** Test the stored keys with the provider itself. Nothing is paid and nothing is sent to anyone. */
    public function verify(string $provider): RedirectResponse
    {
        $row = TenantIntegration::where('provider', $provider)->first();
        if (! $row) {
            return back()->with('error', 'احفظ المفاتيح أولًا.');
        }

        if ($provider === 'paymob') {
            // The check opens a payment intention at Paymob (1.000, sent to no one, gone in ten minutes): only when the
            // staff confirmed it in its dialog, never by a stray request.
            if (! request()->boolean('confirm_intention')) {
                return back()->with('error', 'اختبار الاتصال يفتح لدى Paymob صفحة دفع تجريبية: أكّده من نافذة التأكيد. فحص الإعدادات لا يحتاج اتصالًا.');
            }
            $result = app(PaymobClient::class)->probe($row, $this->tenants->require()->currency);
        } else {
            $result = app(MetaCloudGateway::class)->describeNumber($row);
            if ($result['ok']) {
                $number = $result['number'];
                $row->markVerified(array_filter([
                    'verified_name' => $number['verified_name'] ?? null,
                    'quality_rating' => $number['quality_rating'] ?? null,
                    'display_phone' => $row->option('display_phone') ?: ($number['display_phone'] ?? null),
                    'platform_type' => $number['platform_type'] ?? null,
                    'connection_state' => 'connected',
                ], fn ($v) => $v !== null) + (array_key_exists('coexistence', $number) && $number['coexistence'] !== null ? ['coexistence' => $number['coexistence']] : []));
            } elseif ($row->credential('phone_number_id') && ($row->credential('access_token') || $row->credential('api_key'))) {
                $row->markFailed($result['message']);
            }
        }

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /** @return array<string, mixed> */
    /** The five latest payment links, as the finance screen lists them (PaymentLinkController::props). */
    private function recentLinks(): array
    {
        $links = PaymentLinkController::props(app(PaymentLinks::class), app(OnlinePaymentService::class))['paymentLinks'];
        $links['rows'] = collect($links['rows'])->take(5)->values();

        return $links;
    }

    private function form(string $provider, ?TenantIntegration $row): array
    {
        $keys = self::SECRETS[$provider];

        return [
            'is_enabled' => (bool) $row?->is_enabled,
            'mode' => $row?->mode ?? 'test',
            'present' => $row ? $row->credentialPresence($keys) : array_fill_keys($keys, false),
            'public' => $provider === 'whatsapp'
                ? ['phone_number_id' => $row?->credential('phone_number_id'), 'display_phone' => $row?->option('display_phone'), 'vendor' => $row?->option('vendor') ?? MetaCloudGateway::VENDOR_META]
                : ['public_key' => $row?->credential('public_key') ? substr((string) $row->credential('public_key'), 0, 12).'…' : null],
            'last_error' => $row?->last_error,
            'last_error_at' => $row?->last_error_at?->format('Y-m-d H:i'),
            'last_checked_at' => $row?->last_checked_at?->format('Y-m-d H:i'),
        ];
    }
}
