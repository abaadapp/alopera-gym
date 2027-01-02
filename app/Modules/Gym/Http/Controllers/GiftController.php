<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Phone;
use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\GiftService;
use App\Modules\Gym\Services\GiftWhatsApp;
use App\Modules\Gym\Services\MemberService;
use App\Modules\Payments\Services\OnlinePaymentService;
use App\Modules\Website\Support\GiftLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «هدايا الاشتراكات» (#192): issue a gift for an existing plan and collect it with the usual methods (its own invoice,
 * through PaymentService), list them, redeem one for a member (existing or new) and cancel one not used.
 * Money and state stay in GiftService: nothing here marks a gift paid or redeems it outside it.
 */
final class GiftController extends Controller
{
    /** The desk's methods; a bank transfer is recorded pending, and the gift waits for finance to confirm it. */
    private const METHODS = ['cash', 'card', 'bank_transfer', 'other'];

    private const CONSENT = 'تأكد من الرقم ومن موافقة المستلمة، ثم أشّر على الإقرار: تُرسل الهدية إليها فور الدفع.';

    public function __construct(private readonly GiftService $gifts, private readonly GiftLinks $links) {}

    public function index(Request $request): Response
    {
        $filter = $request->string('filter')->toString() ?: 'all';
        $today = today()->toDateString();
        $term = trim($request->string('q')->toString());

        $query = BranchContext::scope(GiftMembership::with(['invoice:id,number,status,total,paid_total,credited_total', 'member:id,full_name,member_no', 'whatsappMessage:id,status']))
            ->when($filter === 'paid', fn ($q) => $q->where('status', GiftMembership::PAID)->where(fn ($w) => $w->whereNull('expires_on')->orWhere('expires_on', '>=', $today)))
            ->when($filter === 'expired', fn ($q) => $q->where(fn ($w) => $w->where('status', GiftMembership::EXPIRED)
                ->orWhere(fn ($p) => $p->where('status', GiftMembership::PAID)->where('expires_on', '<', $today))))
            ->when(in_array($filter, [GiftMembership::PENDING, GiftMembership::REDEEMED, GiftMembership::CANCELLED, GiftMembership::REFUNDED], true), fn ($q) => $q->where('status', $filter))
            ->when($term !== '', function ($q) use ($term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('number', 'ilike', $like)->orWhere('giver_name', 'ilike', $like)->orWhere('recipient_name', 'ilike', $like));
            })
            ->latest('id');

        $user = $request->user();

        return Inertia::render('Gym/Gifts/Index', [
            'gifts' => $query->paginate(in_array($request->integer('per_page'), [25, 50, 100], true) ? $request->integer('per_page') : 25)->withQueryString()
                ->through(fn (GiftMembership $g) => GymPresenter::gift($g)),
            'counts' => BranchContext::scope(GiftMembership::selectRaw('status, count(*) as how_many'))->groupBy('status')->pluck('how_many', 'status'),
            'plans' => $user->can('gifts.create') ? $this->giftablePlans() : [],
            // Training and nutrition packages open to gifting (package gifts, 2026-12-02).
            'packages' => $user->can('gifts.create') ? $this->giftablePackages() : [],
            'methods' => $user->can('payments.record') ? $user->tenant->paymentMethods(self::METHODS) : [],
            // The club's window, for the policy the desk tells the buyer before payment.
            'redeemDays' => $this->gifts->redeemDays(),
            'filters' => $request->only('filter', 'q', 'per_page'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            // The gift's type first (a club membership, a training or a nutrition package), then the plan or package.
            'kind' => ['nullable', 'in:'.implode(',', GiftMembership::KINDS)],
            'membership_plan_id' => ['nullable', 'required_if:kind,membership', 'required_without:kind', 'prohibited_if:kind,training,nutrition', TenantRule::exists('gym_membership_plans')->where('is_active', true)->where('giftable', true)->whereNull('deleted_at')],
            'pt_package_id' => ['nullable', 'required_if:kind,training,nutrition', 'prohibited_if:kind,membership', TenantRule::exists('gym_pt_packages')->where('is_active', true)->where('giftable', true)->whereNull('deleted_at')],
            'giver_name' => ['required', 'string', 'max:120'],
            'giver_phone' => ['nullable', 'string', 'max:32', Phone::rule()],
            'giver_email' => ['nullable', 'email', 'max:190'],
            'recipient_name' => ['required', 'string', 'max:120'],
            'recipient_phone' => ['required', 'string', Phone::mobileRule('أدخل رقم واتساب صحيحًا للمستلمة، مثل 9XXXXXXX أو ‎+968 9XXX XXXX.')],
            // No free-text message from the giver any more (the site's form has none either): an older gift's stays on
            // its card. The recipient's WhatsApp language and the giver's wish to stay unnamed to her, as the buyer says at the desk.
            'message_language' => ['nullable', 'in:'.implode(',', array_keys(GiftMembership::LANGUAGES))],
            'is_anonymous' => ['boolean'],
            // The giver checked the number with staff and says the recipient agrees: the gift is sent once paid, so none is
            // issued without it (left unticked, it waited for a message from her nobody knew to ask for).
            'recipient_consent' => ['accepted'],
            // «لاحقًا» issues the gift with its invoice open; it becomes usable once the invoice is paid in full.
            'payment_method' => ['required', 'in:later,'.implode(',', self::METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:120', 'required_if:payment_method,card'],
            'client_key' => SubmittedOnce::RULE,
        ], ['recipient_consent.accepted' => self::CONSENT]);
        abort_if($data['payment_method'] !== 'later' && ! $request->user()->can('payments.record'), 403);
        $package = filled($data['pt_package_id'] ?? null) ? PtPackage::findOrFail($data['pt_package_id']) : null;
        if ($package && ($data['kind'] ?? null) !== $package->serviceKind()) {
            throw ValidationException::withMessages(['pt_package_id' => 'اختر باقة من نوع الهدية المختار.']);
        }

        $gift = SubmittedOnce::run($data['client_key'] ?? null, 'gift-issue', fn () => DB::transaction(function () use ($data, $package) {
            $item = $package ?? MembershipPlan::findOrFail($data['membership_plan_id']);
            $gift = $this->gifts->issue($item, $data + ['branch_id' => app(BranchContext::class)->id()], 'staff');
            if ($data['payment_method'] !== 'later' && $gift->invoice->isOpen()) {
                app(PaymentService::class)->record($gift->invoice, $gift->invoice->balance(), $data['payment_method'], [
                    'reference' => $data['payment_reference'] ?? null,
                    'notes' => 'عند إصدار الهدية '.$gift->number,
                ]);
            }

            return $gift->fresh();
        }));

        return redirect()->route('club.gifts.show', $gift)->with('success', match (true) {
            $gift->status === GiftMembership::PAID && $gift->whatsapp_message_id !== null => 'صدرت الهدية '.$gift->number.' وهي مدفوعة، وجُهّزت رسالتها إلى واتساب المستلمة.',
            $gift->status === GiftMembership::PAID => 'صدرت الهدية '.$gift->number.' وهي مدفوعة، ولم تُرسل رسالتها بعد: السبب في «واتساب المستلمة».',
            $data['payment_method'] === 'bank_transfer' => 'صدرت الهدية '.$gift->number.'. التحويل ينتظر تأكيد المالية، وتصبح الهدية صالحة بعده.',
            default => 'صدرت الهدية '.$gift->number.' بانتظار الدفع، وتصبح صالحة بعد سداد فاتورتها كاملة.',
        });
    }

    public function show(Request $request, GiftMembership $gift): Response
    {
        $gift->load(['invoice', 'member:id,full_name,member_no']);
        $user = $request->user();
        $people = User::whereIn('id', array_filter([$gift->created_by, $gift->redeemed_by]))->pluck('name', 'id');
        // The link and its share card while the gift is usable, and for reference once used; not on a closed one.
        $linkReady = in_array($gift->displayStatus(), [GiftMembership::PAID, GiftMembership::REDEEMED], true);
        $online = app(OnlinePaymentService::class);

        return Inertia::render('Gym/Gifts/Show', [
            'gift' => GymPresenter::gift($gift) + [
                'created_by' => $people[$gift->created_by] ?? null,
                'redeemed_by' => $people[$gift->redeemed_by] ?? null,
                'plan_snapshot' => array_intersect_key($gift->plan_snapshot ?? [], array_flip(['type', 'sessions_limit', 'freeze_allowed', 'max_freeze_days', 'max_freezes'])),
            ],
            // The link and its share text only once the gift is paid: before that it opens nothing usable.
            'link' => $linkReady ? $this->links->card($gift) : null,
            'whatsapp' => $gift->isRedeemable() ? $this->links->whatsapp($gift) : null,
            // While it waits for its money: the pay page the buyer can be sent, when the club takes online payments.
            'pay_link' => $gift->status === GiftMembership::PENDING && $gift->invoice?->isOpen() && $online->available()
                ? route('site.pay.show', ['club' => app(TenantContext::class)->require()->slug, 'token' => $gift->invoice->public_token]) : null,
            'pending_transfer' => $gift->invoice_id ? Payment::where('invoice_id', $gift->invoice_id)->where('status', Payment::PENDING)->exists() : false,
            'events' => AuditLog::where('tenant_id', $gift->tenant_id)->where('subject_type', $gift->getMorphClass())->where('subject_id', $gift->id)
                ->where('event', 'like', 'gift.%')->latest('id')->limit(30)->get(['id', 'event', 'actor_name', 'created_at'])
                ->map(fn (AuditLog $a) => ['id' => $a->id, 'event' => $a->event, 'by' => $a->actor_name, 'at' => $a->created_at?->toIso8601String()]),
            'methods' => $user->can('payments.record') && $user->can('gifts.create') && $gift->status === GiftMembership::PENDING ? $user->tenant->paymentMethods(self::METHODS) : [],
            'delivery_panel' => $this->whatsappPanel($gift, $user),
            'redeem' => [
                'min' => today()->toDateString(),
                'max' => today()->addDays(GiftService::MAX_START_DAYS)->toDateString(),
                'can_search' => $user->can('gifts.redeem'),
                // A package gift starts the day it is taken; staff may pick its coach (the package's by default).
                'trainers' => $gift->isPackage() && $gift->isRedeemable() && $user->can('gifts.redeem')
                    ? Trainer::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn (Trainer $t) => ['id' => $t->id, 'name' => $t->name])->all() : [],
                'default_trainer_id' => $gift->isPackage() ? ($gift->plan_snapshot['trainer_id'] ?? null) : null,
            ],
        ]);
    }

    /** Collect the gift's invoice in full with a desk method (PaymentService); InvoicePaid makes the gift usable. */
    public function pay(Request $request, GiftMembership $gift): RedirectResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:'.implode(',', self::METHODS)],
            'reference' => ['nullable', 'string', 'max:120', 'required_if:method,card'],
            'client_key' => SubmittedOnce::RULE,
        ]);

        SubmittedOnce::run($data['client_key'] ?? null, 'gift-payment:'.$gift->id, function () use ($gift, $data) {
            $invoice = $gift->invoice_id ? Invoice::find($gift->invoice_id) : null;
            if ($gift->status !== GiftMembership::PENDING || ! $invoice?->isOpen()) {
                throw new BusinessRuleException('gift.not_pending', 'لا مبلغ مستحق على هذه الهدية.');
            }
            if (Payment::where('invoice_id', $invoice->id)->where('status', Payment::PENDING)->exists()) {
                throw new BusinessRuleException('gift.transfer_pending', 'على فاتورة الهدية تحويل ينتظر تأكيد المالية.');
            }

            return app(PaymentService::class)->record($invoice, $invoice->balance(), $data['method'], [
                'reference' => $data['reference'] ?? null,
                'notes' => 'تحصيل الهدية '.$gift->number,
            ]);
        });

        $gift->refresh();

        return back()->with('success', $gift->status === GiftMembership::PAID
            ? 'تم تحصيل الهدية '.$gift->number.' وهي جاهزة للمشاركة.'
            : 'سُجّل التحويل وينتظر تأكيد المالية، وتصبح الهدية صالحة بعد التأكيد.');
    }

    /** «تفعيل الهدية»: for a member found by search, or one created here; once, whoever asks first (GiftService). */
    public function redeem(Request $request, GiftMembership $gift): RedirectResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:existing,new'],
            'member_id' => ['required_if:mode,existing', 'nullable', TenantRule::exists('gym_members')->whereNull('deleted_at')],
            'full_name' => ['required_if:mode,new', 'nullable', 'string', 'max:160'],
            'phone' => ['required_if:mode,new', 'nullable', 'string', 'max:32', Phone::mobileRule()],
            'email' => ['nullable', 'email', 'max:255', TenantRule::unique('gym_members', 'email')],
            // A plan's period starts on the day chosen; a package starts the day it is taken.
            'starts_on' => [$gift->isPackage() ? 'nullable' : 'required', 'date_format:Y-m-d'],
            'trainer_id' => ['nullable', TenantRule::exists('gym_trainers')],
        ]);

        $gift = DB::transaction(function () use ($data, $gift) {
            $member = $data['mode'] === 'existing'
                ? Member::findOrFail($data['member_id'])
                : app(MemberService::class)->create([
                    'full_name' => $data['full_name'], 'phone' => $data['phone'], 'email' => $data['email'] ?? null,
                    'branch_id' => app(BranchContext::class)->assign($gift->branch_id),
                ]);

            $trainer = filled($data['trainer_id'] ?? null) ? Trainer::findOrFail($data['trainer_id']) : null;

            return $this->gifts->redeem($gift, $member, $data['starts_on'] ?? null, 'staff', trainer: $trainer);
        });

        return back()->with('success', 'تم تفعيل الهدية '.$gift->number.' للمشترك '.$gift->member?->full_name.($gift->isPackage() ? '، وبدأت الباقة اليوم.' : '.'));
    }

    /** A new confirmation code for the recipient's number (the old one stops); nothing is sent. */
    public function newCode(GiftMembership $gift): RedirectResponse
    {
        abort_unless(in_array($gift->status, [GiftMembership::PENDING, GiftMembership::PAID], true) && ! $gift->phoneVerified(), 404);
        app(GiftWhatsApp::class)->newCode($gift);

        return back()->with('success', 'صدر رمز تأكيد جديد لرقم المستلمة، والرمز السابق لم يعد يعمل.');
    }

    /** Correct the recipient's number, its owner's agreement said again: a paid gift goes to it now, with a new link when the old one may have gone out. */
    public function changeRecipient(Request $request, GiftMembership $gift): RedirectResponse
    {
        $data = $request->validate([
            'recipient_phone' => ['required', 'string', Phone::mobileRule('أدخل رقم واتساب صحيحًا للمستلمة، مثل 9XXXXXXX أو ‎+968 9XXX XXXX.')],
            'recipient_consent' => ['accepted'],
        ], ['recipient_consent.accepted' => self::CONSENT], ['recipient_phone' => 'رقم واتساب المستلمة']);
        $exposed = $gift->paid_at !== null || $gift->whatsapp_message_id !== null;
        $gift = app(GiftWhatsApp::class)->changeRecipient($gift, $data['recipient_phone'], consent: true);

        return back()->with('success', 'غُيّر رقم المستلمة'.($gift->whatsapp_message_id !== null ? '، وجُهّزت رسالة الهدية إليه' : '، وتُرسل إليه الهدية بعد اكتمال الدفع').($exposed ? '، وأُصدر للهدية رابط جديد أوقف القديم.' : '.'));
    }

    /** Send the gift's message again (none went, or the last failed); twice at once is still one. */
    public function resend(Request $request, GiftMembership $gift): RedirectResponse
    {
        $data = $request->validate(['client_key' => SubmittedOnce::RULE, 'recipient_consent' => ['boolean']]);
        SubmittedOnce::run($data['client_key'] ?? null, 'gift-resend', fn () => app(GiftWhatsApp::class)->resend($gift, (bool) ($data['recipient_consent'] ?? false)));

        return back()->with('success', 'جُهّزت رسالة الهدية '.$gift->number.' للإرسال إلى واتساب المستلمة.');
    }

    /**
     * The WhatsApp side of the gift: the number's confirmation (its code, message and link only for whoever issues
     * gifts, to pass on), the message's delivery, and what this user may do about it.
     *
     * @return array<string, mixed>
     */
    private function whatsappPanel(GiftMembership $gift, User $user): array
    {
        $whatsapp = app(GiftWhatsApp::class);
        $verification = $whatsapp->verification($gift);
        if (! $user->can('gifts.create')) {
            $verification = array_merge($verification, ['code' => null, 'text' => null, 'link' => null]);
        }
        $delivery = $whatsapp->delivery($gift);
        $open = in_array($gift->status, [GiftMembership::PENDING, GiftMembership::PAID], true);

        return [
            'verification' => $verification,
            'delivery' => $delivery,
            'can_new_code' => $user->can('gifts.create') && $open && ! $gift->phoneVerified() && in_array($verification['state'], ['waiting', 'expired'], true),
            'can_change' => $user->can('gifts.manage') && $open,
            'can_resend' => $user->can('gifts.manage') && $delivery['can_send'],
        ];
    }

    /** «رابط جديد»: the old link stops at once; the new one is shown on the page to copy or share. */
    public function rotateLink(GiftMembership $gift): RedirectResponse
    {
        $gift = $this->gifts->rotateLink($gift);

        return back()->with('success', 'أُصدر رابط جديد للهدية '.$gift->number.'، والرابط السابق لم يعد يعمل.');
    }

    public function cancel(Request $request, GiftMembership $gift): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:250']]);
        $gift = $this->gifts->cancel($gift, $data['reason']);

        return back()->with('success', $gift->paid_at !== null
            ? 'أُلغيت الهدية '.$gift->number.'. المبلغ المدفوع باقٍ على فاتورتها: ردّه من المالية بإشعار دائن.'
            : 'أُلغيت الهدية '.$gift->number.' وفاتورتها.');
    }

    /** The member search of the redeem dialog, for whoever may redeem (the members list may be closed to them). */
    public function members(Request $request): JsonResponse
    {
        return response()->json(Member::with(['currentMembership', 'upcomingMembership', 'currentTraining.package'])->search($request->string('q')->toString())->limit(10)->get()
            ->map(fn (Member $m) => GymPresenter::memberRow($m, GymPresenter::seesMembershipMoney($request->user()))));
    }

    /** @return list<array<string, mixed>> */
    private function giftablePackages(): array
    {
        return PtPackage::where('is_active', true)->where('giftable', true)->orderBy('price')->orderBy('id')->get()
            ->map(fn (PtPackage $p) => ['id' => $p->id, 'name' => $p->name, 'price' => $p->price, 'kind' => $p->serviceKind(),
                'sessions_count' => (int) $p->sessions_count, 'session_minutes' => (int) $p->session_minutes,
                'validity_days' => $p->validity_days !== null ? (int) $p->validity_days : null, 'is_public' => (bool) $p->is_public])
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function giftablePlans(): array
    {
        return MembershipPlan::where('is_active', true)->where('giftable', true)->orderBy('sort')->orderBy('id')->get()
            ->map(fn (MembershipPlan $p) => ['id' => $p->id, 'name' => $p->name, 'price' => $p->price, 'duration_label' => $p->durationLabel(), 'is_public' => (bool) $p->is_public])
            ->all();
    }
}
