<?php

namespace App\Modules\Messaging\Http\Controllers;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Phone;
use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\MessageGuide;
use App\Modules\Messaging\Services\MetaTemplates;
use App\Modules\Messaging\Services\TemplateCatalog;
use App\Modules\Messaging\Services\WhatsAppAutomation;
use App\Modules\Messaging\Services\WhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «الإعدادات ← رسائل الواتساب» (owner's decision, 2026-11-25): every message the system sends, what it is for, when and
 * how it goes out, and its text — edited here and sent to Meta for review on saving, «قيد المراجعة» until Meta approves
 * it. A message is never deleted from here.
 */
class WhatsAppMessagesController extends Controller
{
    /** How often opening the page reads the states from Meta again. */
    private const FRESH_MINUTES = 3;

    public function index(TenantContext $tenants, MetaTemplates $meta): Response
    {
        $tenant = $tenants->require();
        TemplateCatalog::seedDefaults();
        $unavailable = $meta->unavailable();
        $syncError = null;
        $stale = MessageTemplate::query()->where(fn ($q) => $q->whereNull('meta_synced_at')->orWhere('meta_synced_at', '<', now()->subMinutes(self::FRESH_MINUTES)))->exists();
        if ($unavailable === null && $stale) {
            try {
                $meta->sync();
            } catch (BusinessRuleException $e) {
                $syncError = $e->getMessage();
            }
        }

        $events = collect(WhatsAppAutomation::EVENTS);
        $order = array_flip(array_keys(MessageGuide::MESSAGES));
        $messages = MessageTemplate::query()->get()
            ->sortBy(fn (MessageTemplate $t) => $order[$t->key] ?? 1000 + $t->id)->values()
            ->map(function (MessageTemplate $t) use ($events, $tenant) {
                $guide = MessageGuide::MESSAGES[$t->key] ?? ['group' => 'campaigns', 'purpose' => 'رسالة تختارينها عند إرسال حملة لمشتركين.', 'when' => 'عندما ترسلين حملة تستخدمها.', 'how' => 'يدويًا من «الحملات»', 'to' => 'المشتركين الذين تختارينهم'];
                $event = $events->search(fn ($e) => in_array($t->key, $e['templates'], true));

                return [
                    'id' => $t->id,
                    'key' => $t->key,
                    'title' => TemplateCatalog::EVENTS[$t->key]['label'] ?? $t->name,
                    'meta_name' => $t->name,
                    'language' => $t->language,
                    'category' => $t->category,
                    'body' => $t->body,
                    'status' => $t->status,
                    // «إرسال تجربة»: only a message Meta approved, with the values its event sends.
                    'can_try' => $t->isUsable() && TemplateCatalog::isCurrent($t),
                    'rejection_reason' => $t->rejection_reason,
                    'submitted_at' => $t->submitted_at?->format('Y-m-d H:i'),
                    // Switched off in «الرسائل التلقائية»: the message is not sent even when approved.
                    'automatic_off' => $event !== false && ! WhatsAppAutomation::on($tenant, $event),
                    'values' => collect((array) $t->variables)->values()->map(fn ($v, $i) => ['n' => $i + 1, 'name' => $v, 'label' => MessageGuide::value($v)[0], 'example' => MessageGuide::value($v)[1]])->all(),
                ] + $guide;
            });

        return Inertia::render('Club/Settings/WhatsAppMessages', [
            'groups' => MessageGuide::GROUPS + ['campaigns' => 'رسائل الحملات'],
            'messages' => $messages,
            'unavailable' => $unavailable,
            'syncError' => $syncError,
            // A trial just sent from this page, followed until WhatsApp answers.
            'trial' => session('test_message'),
        ]);
    }

    /** Saves the new text and sends it to Meta for review. */
    public function update(Request $request, MessageTemplate $template, MetaTemplates $meta): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $meta->submit($template, $data['body']);

        return back()->with('success', 'حُفظت الرسالة وأُرسلت إلى Meta للمراجعة. تبقى «قيد المراجعة» حتى توافق عليها Meta، وعادةً خلال دقائق إلى 24 ساعة.');
    }

    /**
     * «إرسال تجربة»: an approved message, with its example values, to a mobile number staff type (WhatsAppService::
     * queueTrial — audited, limited, no member or chat touched). The page then follows it (trialStatus).
     */
    public function trial(Request $request, MessageTemplate $template, WhatsAppService $whatsapp): RedirectResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32', Phone::mobileRule()]], [], ['phone' => 'رقم الجوال']);
        $message = $whatsapp->queueTrial($template, $data['phone']);

        return back()->with('success', 'أُرسلت رسالة التجربة إلى الطابور. تظهر نتيجتها هنا بعد لحظات.')
            ->with('test_message', ['id' => $message->id, 'template' => $template->id]);
    }

    /** What WhatsApp answered for a trial send: queued, sent, delivered, read, or failed with Meta's reason. */
    public function trialStatus(Message $message): JsonResponse
    {
        abort_unless(str_starts_with((string) $message->dedupe_key, 'test:'), 404);
        $failed = in_array($message->status, [Message::FAILED, Message::SKIPPED], true);

        return response()->json([
            'status' => $message->status,
            'error' => $failed ? Message::failureReason($message->error_code, $message->error_message) : ($message->status === Message::UNCERTAIN ? Message::UNCERTAIN_TEXT : null),
            // The development driver (WHATSAPP_DRIVER=log) answers without sending anything.
            'logged' => str_starts_with((string) $message->provider_message_id, 'log.'),
        ]);
    }

    /** Reads every message's state from Meta now. */
    public function refresh(MetaTemplates $meta): RedirectResponse
    {
        if (($why = $meta->unavailable()) !== null) {
            return back()->with('error', $why);
        }
        $changed = $meta->sync();

        return back()->with('success', $changed > 0 ? 'تم تحديث حالة الرسائل من Meta.' : 'الحالات محدّثة، لا جديد من Meta.');
    }
}
