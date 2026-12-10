<?php

namespace App\Modules\Messaging\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Notifications\StaffAlerts;
use App\Core\Papers\Papers;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Phone;
use App\Core\Tenancy\TenantContext;
use App\Models\TenantIntegration;
use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Models\Member;
use App\Modules\Messaging\Gateways\GatewayResult;
use App\Modules\Messaging\Gateways\MetaCloudGateway;
use App\Modules\Messaging\Gateways\WhatsAppGateway;
use App\Modules\Messaging\Jobs\SendWhatsAppMessage;
use App\Modules\Messaging\Models\Attachment;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Models\StatusBacklog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Queues and sends WhatsApp messages for the current club.
 *
 * Every message is a row first (status `queued` or `scheduled`) and is sent by
 * a queued job after the surrounding transaction commits, so a rolled-back
 * sale never texts the member.
 */
final class WhatsAppService
{
    /**
     * Hand a queued message to the queue once the transaction that wrote it commits. A queue that refuses it then (down,
     * unreachable) neither undoes nor fails what was committed with it (a payment, a sale): the error is reported and the
     * message waits, scheduled for now, for messaging:dispatch-scheduled to hand it over again on its next run. The job
     * sends only a message still queued, so a message handed over twice is sent once.
     */
    public static function queueAfterCommit(Message $message): void
    {
        DB::afterCommit(fn () => self::dispatchOrRetry($message->id, $message->tenant_id));
    }

    /** Hand the message to the queue now; refused, it goes back to scheduled-for-now, to be handed over on the next run. */
    public static function dispatchOrRetry(int $messageId, int $tenantId): bool
    {
        try {
            Bus::dispatch(new SendWhatsAppMessage($messageId, $tenantId));

            return true;
        } catch (Throwable $e) {
            report($e);
            try {
                Message::whereKey($messageId)->where('status', Message::QUEUED)->update(['status' => Message::SCHEDULED, 'scheduled_at' => now()]);
            } catch (Throwable $again) {
                report($again); // the database is gone too: the message stays queued, as it was
            }

            return false;
        }
    }

    /** Meta error codes that concern the account or its credentials, not one message. */
    private const CONNECTION_ERRORS = ['190', '10', '100', '200', '368', '131031', '133010'];

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly WhatsAppGateway $gateway,
        private readonly Conversations $conversations,
        private readonly MediaStore $media,
    ) {}

    public function integration(): ?TenantIntegration
    {
        return TenantIntegration::where('provider', TenantIntegration::WHATSAPP)->first();
    }

    public function enabled(): bool
    {
        return (bool) $this->integration()?->is_enabled;
    }

    /**
     * Switched on and holding the keys sending needs (MetaCloudGateway::hasKeys). What starts sending to many at once (a
     * campaign) asks this, not enabled(): a switch on without the Phone number ID or the token sends nothing.
     */
    public function ready(): bool
    {
        $integration = $this->integration();

        return $integration !== null && $integration->is_enabled && MetaCloudGateway::hasKeys($integration);
    }

    /**
     * Why a queued template message may no longer go, or null when it may: consent is checked again as it is sent, so a
     * STOP (or consent withdrawn by staff) after it was queued wins. Marketing: a campaign's message or a marketing
     * template, as queueTemplate() decides it.
     */
    public function consentRefusal(Message $message): ?string
    {
        if ($message->type !== 'template' || $message->member_id === null) {
            return null;
        }
        $member = Member::find($message->member_id);
        $marketing = $message->campaign_id !== null || MessageTemplate::where('key', $message->template_key)->value('category') === 'marketing';

        return match (true) {
            ! $member => 'member_missing',
            ! $member->whatsapp_opt_in => 'opted_out',
            $marketing && ! $member->canReceiveMarketing() => 'no_marketing_consent',
            default => null,
        };
    }

    /**
     * Queue a template message for an event.
     *
     * @param  array<string, string>  $values  available variable values by name
     */
    public function queueTemplate(Member $member, string $key, array $values, ?Model $related = null, ?string $dedupeKey = null, ?\DateTimeInterface $at = null, ?int $campaignId = null, bool $marketing = false): ?Message
    {
        if (! $this->enabled()) {
            return null;
        }

        $template = MessageTemplate::where('key', $key)->first();
        // Campaigns and marketing-category templates need marketing consent; service messages do not.
        $marketing = $marketing || $campaignId !== null || $template?->category === 'marketing';
        $skip = match (true) {
            ! $template => 'template_missing',
            ! $template->isUsable() => 'template_not_approved',
            // An invoice's values (its number, amount, links) come from an invoice: never sent empty, from any path —
            // a campaign, the chat or the member's page fill a member's values only (owner's decision, 2026-11-21).
            collect(array_intersect((array) $template->variables, InvoiceMessage::INVOICE_VALUES))->contains(fn ($name) => trim((string) ($values[$name] ?? '')) === '') => 'missing_values',
            ! $member->whatsapp_opt_in => 'opted_out',
            $marketing && ! $member->canReceiveMarketing() => 'no_marketing_consent',
            Phone::normalize($member->phone) === '' => 'no_phone',
            default => null,
        };

        $params = $template ? array_map(fn ($name) => (string) ($values[$name] ?? ''), $template->variables ?? []) : [];

        if ($dedupeKey !== null && Message::where('dedupe_key', $dedupeKey)->exists()) {
            return null; // already sent for this event
        }

        // Shown in the member's WhatsApp chat when there is one; an automatic notice never starts a chat by itself.
        $conversation = Phone::normalize($member->phone) !== '' ? Conversation::where('phone', Phone::normalize($member->phone))->first() : null;

        try {
            // Savepoint: a duplicate must not abort the caller's transaction (PostgreSQL aborts the whole block on error).
            $message = DB::transaction(fn () => Message::create([
                'conversation_id' => $conversation?->id,
                'member_id' => $member->id,
                'campaign_id' => $campaignId,
                'direction' => 'outbound',
                'source' => Auth::guard('web')->check() ? Message::SOURCE_PLATFORM : Message::SOURCE_AUTOMATION,
                'type' => 'template',
                'to_phone' => Phone::normalize($member->phone),
                'template_key' => $key,
                'template_name' => $template?->name,
                'template_params' => $params,
                'body' => $template?->render($params),
                'status' => $skip ? Message::SKIPPED : ($at ? Message::SCHEDULED : Message::QUEUED),
                'error_code' => $skip,
                'dedupe_key' => $dedupeKey,
                'related_type' => $related?->getMorphClass(),
                'related_id' => $related?->getKey(),
                'scheduled_at' => $at,
                'sent_by' => Auth::guard('web')->id(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return null; // already sent for this dedupe key
        }

        if ($conversation && ! $skip) {
            $this->conversations->recorded($conversation, $message);
        }

        if (! $skip && ! $at) {
            self::queueAfterCommit($message);
        }

        return $message;
    }

    /**
     * Queue an approved template to a number that need not be a member's (a gift's recipient, #192): no member is made
     * or linked for it. The caller holds the consent (a gift: the recipient's own message from the number). It shows in
     * that number's chat when there is one. `$shown` are the values the stored body is written with, for whoever reads
     * the log or the chat, when a real value must not be kept there (a gift's secret link); the real ones are sent.
     * Null when WhatsApp is off for the club or this dedupe key was already used.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $shown
     */
    public function queuePhoneTemplate(string $phone, string $key, array $values, Model $related, string $dedupeKey, array $shown = []): ?Message
    {
        if (! $this->enabled() || Message::where('dedupe_key', $dedupeKey)->exists()) {
            return null;
        }

        $template = MessageTemplate::where('key', $key)->first();
        $phone = Phone::normalize($phone);
        $skip = match (true) {
            ! $template => 'template_missing',
            ! $template->isUsable() => 'template_not_approved',
            $phone === '' => 'no_phone',
            default => null,
        };
        $params = $template ? array_map(fn ($name) => (string) ($values[$name] ?? ''), $template->variables ?? []) : [];
        $display = $template ? array_map(fn ($name) => (string) ($shown[$name] ?? $values[$name] ?? ''), $template->variables ?? []) : [];
        $conversation = $phone !== '' ? Conversation::where('phone', $phone)->first() : null;

        try {
            $message = DB::transaction(fn () => Message::create([
                'conversation_id' => $conversation?->id,
                'direction' => 'outbound',
                'source' => Auth::guard('web')->check() ? Message::SOURCE_PLATFORM : Message::SOURCE_AUTOMATION,
                'type' => 'template',
                'to_phone' => $phone ?: null,
                'template_key' => $key,
                'template_name' => $template?->name,
                'template_params' => $params,
                'body' => $template?->render($display),
                'status' => $skip ? Message::SKIPPED : Message::QUEUED,
                'error_code' => $skip,
                'dedupe_key' => $dedupeKey,
                'related_type' => $related->getMorphClass(),
                'related_id' => $related->getKey(),
                'sent_by' => Auth::guard('web')->id(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        if ($conversation && ! $skip) {
            $this->conversations->recorded($conversation, $message);
        }
        if (! $skip) {
            self::queueAfterCommit($message);
        }

        return $message;
    }

    /**
     * Queue a template message to a staff member (an internal alert such as a document about to expire). Only
     * an approved template is sent; a staff member without a phone is skipped. Returns null when WhatsApp is
     * off for the club or the alert was already sent (dedupe key).
     *
     * @param  array<string, string>  $values
     */
    public function queueStaffTemplate(User $user, string $key, array $values, ?Model $related, string $dedupeKey): ?Message
    {
        return $this->queueInternalTemplate((string) $user->phone, $key, $values, $dedupeKey, $related);
    }

    /**
     * Queue an approved template to someone of the club itself (a staff member, the owner's own number): no member,
     * no chat, no consent of a customer's. Null when WhatsApp is off or this dedupe key was already used.
     *
     * @param  array<string, string>  $values
     */
    public function queueInternalTemplate(string $phone, string $key, array $values, string $dedupeKey, ?Model $related = null): ?Message
    {
        if (! $this->enabled() || Message::where('dedupe_key', $dedupeKey)->exists()) {
            return null;
        }

        $template = MessageTemplate::where('key', $key)->first();
        $phone = Phone::normalize($phone);
        $skip = match (true) {
            ! $template => 'template_missing',
            ! $template->isUsable() => 'template_not_approved',
            $phone === '' => 'no_phone',
            default => null,
        };
        $params = $template ? array_map(fn ($name) => (string) ($values[$name] ?? ''), $template->variables ?? []) : [];

        try {
            $message = DB::transaction(fn () => Message::create([
                'direction' => 'outbound',
                'source' => Message::SOURCE_AUTOMATION,
                'type' => 'template',
                'to_phone' => $phone ?: null,
                'template_key' => $key,
                'template_name' => $template?->name,
                'template_params' => $params,
                'body' => $template?->render($params),
                'status' => $skip ? Message::SKIPPED : Message::QUEUED,
                'error_code' => $skip,
                'dedupe_key' => $dedupeKey,
                'related_type' => $related?->getMorphClass(),
                'related_id' => $related?->getKey(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        if (! $skip) {
            self::queueAfterCommit($message);
        }

        return $message;
    }

    /** How many trial sends a club may make in an hour (queueTrial). */
    public const TRIALS_PER_HOUR = 10;

    /**
     * A trial of an approved template (owner's trial, 2026-12-10: «إرسال تجربة» on «الإعدادات ← رسائل الواتساب»): sent
     * with the example values Meta reviewed it with (MessageGuide), to a number staff typed — their own, or one whose
     * owner agreed. A path of its own: no member, no chat, nobody's consent read or changed; marked by its dedupe key
     * (`test:`), and audited. The invoice-PDF template carries the sample PDF Meta was shown. Queued after the commit
     * and sent by the worker like any other message, so what it shows is what WhatsApp answered.
     *
     * @throws BusinessRuleException when WhatsApp is off, the template not approved, or the hour's trials are used
     */
    public function queueTrial(MessageTemplate $template, string $phone): Message
    {
        $refusal = match (true) {
            ! $this->enabled() => 'واتساب غير مفعّل للنادي، فلا يُرسل شيء. فعّليه من «التطبيقات التكاملية ← واتساب».',
            ! $template->isUsable() || ! TemplateCatalog::isCurrent($template) => 'تُجرَّب الرسالة بعد أن توافق عليها Meta فقط.',
            RateLimiter::tooManyAttempts($limit = 'whatsapp-trial:'.$template->tenant_id, self::TRIALS_PER_HOUR) => 'وصلتِ إلى حد رسائل التجربة ('.self::TRIALS_PER_HOUR.' في الساعة). حاولي بعد قليل.',
            default => null,
        };
        if ($refusal !== null) {
            throw new BusinessRuleException('whatsapp.trial', $refusal, 'phone');
        }
        RateLimiter::hit($limit, 3600);

        $params = array_map(fn ($name) => MessageGuide::value((string) $name)[1], array_values((array) $template->variables));
        $message = DB::transaction(function () use ($template, $phone, $params) {
            $message = Message::create([
                'direction' => 'outbound',
                'source' => Message::SOURCE_PLATFORM,
                'type' => 'template',
                'to_phone' => Phone::normalize($phone),
                'template_key' => $template->key,
                'template_name' => $template->name,
                'template_params' => $params,
                'body' => $template->render($params),
                'status' => Message::QUEUED,
                'dedupe_key' => 'test:'.Str::uuid(),
                'sent_by' => Auth::guard('web')->id(),
            ]);
            if (TemplateCatalog::header($template->key) === 'document') {
                $bytes = MetaTemplates::samplePdf();
                $message->attachments()->create([
                    'kind' => 'document', 'mime' => 'application/pdf', 'size' => strlen($bytes), 'filename' => 'invoice-sample.pdf',
                    'path' => $this->media->storeBytes($bytes, 'application/pdf', (int) $message->tenant_id), 'status' => Attachment::STORED,
                ]);
            }
            app(AuditLogger::class)->log('whatsapp.template_test_sent', $template, ['message_id' => $message->id, 'to' => '…'.substr((string) $message->to_phone, -4)]);

            return $message;
        });
        self::queueAfterCommit($message);

        return $message;
    }

    /**
     * Free-text reply in a chat; only inside the 24-hour customer-service window (outside it, an approved template).
     * A staff reply marks the chat read; an automatic one (an auto-reply, the opt-out answer) leaves it unread.
     */
    public function reply(Conversation $conversation, string $body): Message
    {
        $staff = Auth::guard('web')->check();
        $open = $conversation->serviceWindowOpen();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'member_id' => $conversation->member_id,
            'direction' => 'outbound',
            'source' => $staff ? Message::SOURCE_PLATFORM : Message::SOURCE_AUTOMATION,
            'type' => 'text',
            'to_phone' => $conversation->phone,
            'body' => $body,
            'status' => $open ? Message::QUEUED : Message::FAILED,
            'error_code' => $open ? null : 'window_closed',
            'error_message' => $open ? null : 'انتهت نافذة الـ24 ساعة؛ استخدم قالبًا معتمدًا.',
            'sent_by' => Auth::guard('web')->id(),
        ]);

        $this->sent($conversation, $message, $staff);
        // A person answered from the panel: the assistant leaves the chat to them.
        if ($staff) {
            WhatsAppAssistant::pause($conversation);
        }

        return $message;
    }

    /**
     * The assistant's buttons, list or link button, in answer to the customer (within the 24-hour window). $summary is
     * what the inbox shows of it (the text and the choices offered).
     *
     * @param  array<string, mixed>  $interactive
     */
    public function replyInteractive(Conversation $conversation, array $interactive, string $summary): Message
    {
        $open = $conversation->serviceWindowOpen();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'member_id' => $conversation->member_id,
            'direction' => 'outbound',
            'source' => Message::SOURCE_AUTOMATION,
            'type' => 'interactive',
            'to_phone' => $conversation->phone,
            'body' => $summary,
            'template_params' => $interactive,
            'status' => $open ? Message::QUEUED : Message::FAILED,
            'error_code' => $open ? null : 'window_closed',
            'error_message' => $open ? null : 'انتهت نافذة الـ24 ساعة؛ استخدم قالبًا معتمدًا.',
        ]);
        $this->sent($conversation, $message, false);

        return $message;
    }

    /** A file sent from the chat (within the 24-hour window), kept on the private disk and uploaded when sent. */
    public function sendMedia(Conversation $conversation, UploadedFile $file, ?string $caption): Message
    {
        $mime = (string) $file->getMimeType();
        $open = $conversation->serviceWindowOpen();

        $message = DB::transaction(function () use ($conversation, $file, $caption, $mime, $open) {
            $message = Message::create([
                'conversation_id' => $conversation->id,
                'member_id' => $conversation->member_id,
                'direction' => 'outbound',
                'source' => Message::SOURCE_PLATFORM,
                'type' => 'media',
                'to_phone' => $conversation->phone,
                'body' => $caption !== null && $caption !== '' ? $caption : null,
                'status' => $open ? Message::QUEUED : Message::FAILED,
                'error_code' => $open ? null : 'window_closed',
                'error_message' => $open ? null : 'انتهت نافذة الـ24 ساعة؛ استخدم قالبًا معتمدًا.',
                'sent_by' => Auth::guard('web')->id(),
            ]);
            $message->attachments()->create([
                'kind' => Attachment::kindFor($mime) ?? 'document',
                'mime' => $mime,
                'size' => $file->getSize(),
                'filename' => mb_substr($file->getClientOriginalName(), 0, 250),
                'caption' => $caption,
                'path' => $this->media->storeUpload($file, $conversation->tenant_id),
                'status' => Attachment::STORED,
            ]);

            return $message;
        });

        $this->sent($conversation, $message, true);

        return $message;
    }

    private function sent(Conversation $conversation, Message $message, bool $staff): void
    {
        $this->conversations->recorded($conversation, $message);
        if ($staff) {
            $conversation->forceFill(['unread_count' => 0])->save();
        }
        if ($message->status === Message::QUEUED) {
            self::queueAfterCommit($message);
        }
    }

    /** Staff are told a message did not reach a member, so the number can be put right (never stops the caller). */
    public static function alertUndelivered(Message $message): void
    {
        rescue(fn () => app(StaffAlerts::class)->whatsappUndelivered($message), null, false);
    }

    /**
     * A delivery status from WhatsApp. Statuses arrive out of order: a message never moves back (read → delivered);
     * a failure is kept with its reason.
     */
    public function applyStatus(Message $message, string $state, ?string $code = null, ?string $error = null): void
    {
        if ($state === 'failed') {
            $was = $message->status;
            $message->forceFill([
                'status' => Message::FAILED,
                'error_code' => $code ?? 'failed',
                'error_message' => $error !== null ? mb_substr($error, 0, 250) : null,
            ])->save();
            if ($was !== Message::FAILED) {
                self::alertUndelivered($message);
            }
        } elseif (isset(Message::PROGRESS[$state]) && Message::PROGRESS[$state] > (Message::PROGRESS[$message->status] ?? -1) && $message->status !== Message::FAILED) {
            $message->forceFill([
                'status' => $state,
                'delivered_at' => in_array($state, [Message::DELIVERED, Message::READ], true) ? ($message->delivered_at ?? now()) : $message->delivered_at,
                'read_at' => $state === Message::READ ? now() : $message->read_at,
            ])->save();
        }

        if ($message->campaign_id) {
            CampaignService::refreshCounts($message->campaign_id);
        }
    }

    /**
     * The worker takes the message for itself before its request goes to WhatsApp (#203): committed at once, so a
     * worker that dies mid-request, an error after WhatsApp answered, or a second worker handed the same message leaves
     * it `sending` — and nothing sends a message that is not `queued`. False when someone else has it, or it is no
     * longer waiting.
     */
    public function claim(Message $message): bool
    {
        if (Message::whereKey($message->id)->where('status', Message::QUEUED)->update(['status' => Message::SENDING, 'updated_at' => now()]) !== 1) {
            return false;
        }
        $message->forceFill(['status' => Message::SENDING])->syncOriginalAttribute('status');

        return true;
    }

    /**
     * A claimed message whose outcome was never recorded: WhatsApp may have it, so it is not sent again and not said
     * to have failed. Staff see «نتيجة الإرسال غير مؤكدة» with what to do.
     */
    public function markUncertain(Message $message, ?string $why = null, ?\DateTimeInterface $claimedBefore = null): bool
    {
        // Only a claim still standing, read again under its row lock: an outcome a worker saved meanwhile (sent,
        // delivered, failed, back in the queue) or a fresh claim (`$claimedBefore`) is never overwritten.
        $settled = DB::transaction(function () use ($message, $why, $claimedBefore) {
            $current = Message::whereKey($message->id)->lockForUpdate()->first();
            if ($current?->status !== Message::SENDING || ($claimedBefore !== null && ! $current->updated_at?->lessThan($claimedBefore))) {
                return null;
            }
            $current->forceFill(['status' => Message::UNCERTAIN, 'error_code' => 'outcome_unknown', 'error_message' => mb_substr($why ?? Message::UNCERTAIN_TEXT, 0, 250)])->save();

            return $current;
        });
        if ($settled === null) {
            return false;
        }
        $message->setRawAttributes($settled->getAttributes(), true);
        if ($message->campaign_id) {
            CampaignService::refreshCounts($message->campaign_id);
        }

        return true;
    }

    /** Claims with no worker behind them any more (a job lost after its claim): their outcome is unknown. */
    public function settleAbandonedClaims(): int
    {
        $count = 0;
        $before = now()->subMinutes(Message::SENDING_STALE_MINUTES);
        Message::where('status', Message::SENDING)->where('updated_at', '<', $before)
            ->eachById(function (Message $message) use (&$count, $before) {
                $count += $this->markUncertain($message, null, $before) ? 1 : 0;
            });

        return $count;
    }

    /** Called by the queue worker, for a message it has claimed. */
    public function deliver(Message $message): GatewayResult
    {
        $integration = $this->integration();

        if (! $integration || ! $integration->is_enabled) {
            $result = GatewayResult::failed('not_configured', 'واتساب غير مفعّل لهذا النادي.');
        } elseif ($message->type === 'template') {
            $template = MessageTemplate::where('key', $message->template_key)->first();
            $header = TemplateCatalog::header($message->template_key) === 'document' ? $this->invoiceDocument($integration, $message) : [];
            $result = $header instanceof GatewayResult ? $header : $this->gateway->sendTemplate(
                $integration,
                (string) $message->to_phone,
                (string) $message->template_name,
                $template?->language ?? 'ar',
                $message->template_params ?? [],
                $header
            );
        } elseif ($message->type === 'media') {
            $result = $this->deliverMedia($integration, $message);
        } elseif ($message->type === 'interactive' && is_array($message->template_params)) {
            // The assistant's buttons, list or link button: the interactive object is kept in template_params.
            $result = $this->gateway->sendInteractive($integration, (string) $message->to_phone, $message->template_params);
        } else {
            $result = $this->gateway->sendText($integration, (string) $message->to_phone, (string) $message->body);
        }

        $this->recordHealth($integration, $result);

        // What WhatsApp answered, kept even through a moment's database trouble: losing it after WhatsApp took the
        // message is what would send it twice. Still not saved, the claim stays and the next attempt marks it uncertain.
        $outcome = [
            'attempts' => $message->attempts + 1,
            'status' => match (true) {
                $result->ok => Message::SENT,
                $result->uncertain => Message::UNCERTAIN,
                $result->retryable => Message::QUEUED, // known not to have reached WhatsApp: waiting for the retry
                default => Message::FAILED,
            },
            'provider_message_id' => $result->messageId ?? $message->provider_message_id,
            'error_code' => $result->ok ? null : $result->errorCode,
            'error_message' => $result->ok ? null : ($result->uncertain ? mb_substr(Message::UNCERTAIN_TEXT.' ('.$result->errorMessage.')', 0, 250) : $result->errorMessage),
            'sent_at' => $result->ok ? now() : $message->sent_at,
        ];
        retry(3, fn () => DB::transaction(function () use ($message, $outcome) {
            $message->forceFill($outcome)->save();

            if ($message->campaign_id) {
                CampaignService::refreshCounts($message->campaign_id);
            }
        }), 100);
        if ($outcome['status'] === Message::FAILED) {
            self::alertUndelivered($message);
        }

        // A status that came before WhatsApp's answer to the send waited for this id.
        if ($result->ok && $message->provider_message_id) {
            StatusBacklog::where('provider_message_id', $message->provider_message_id)->orderBy('id')->get()
                ->each(function (StatusBacklog $early) use ($message) {
                    $this->applyStatus($message->refresh(), $early->status, $early->error_code, $early->error_message);
                    $early->delete();
                });
        }

        return $result;
    }

    /**
     * The invoice the message is about, as its PDF, for the template's header: made once and kept with the message
     * (with its WhatsApp id, so a retry does not upload it again). A failure is the send's result.
     *
     * @return array{type: string, id: string, filename: string}|GatewayResult
     */
    private function invoiceDocument(TenantIntegration $integration, Message $message): array|GatewayResult
    {
        // Its file is kept with it once made (a trial carries the sample PDF from the start: queueTrial).
        $attachment = $message->attachments()->first();
        $invoice = $message->related_type === 'invoice' ? Invoice::find($message->related_id) : null;
        if (! $attachment && ! $invoice) {
            return GatewayResult::failed('no_file', 'لا فاتورة مرتبطة بالرسالة لإرفاق ملفها.');
        }
        $filename = $attachment?->filename ?: 'invoice-'.preg_replace('/[^A-Za-z0-9-]/', '', (string) $invoice?->number).'.pdf';
        if (! $attachment) {
            try {
                $bytes = Papers::for('invoice', $invoice)->pdf()->getContent();
            } catch (Throwable $e) {
                report($e);

                return GatewayResult::failed('no_file', 'تعذّر إنشاء ملف الفاتورة.');
            }
            $attachment = $message->attachments()->create([
                'kind' => 'document', 'mime' => 'application/pdf', 'size' => strlen((string) $bytes), 'filename' => $filename,
                'path' => $this->media->storeBytes((string) $bytes, 'application/pdf', (int) $message->tenant_id), 'status' => Attachment::STORED,
            ]);
        }
        if (! $attachment->provider_media_id) {
            $path = $this->media->absolutePath($attachment);
            if ($path === null) {
                return GatewayResult::failed('no_file', 'ملف الفاتورة غير موجود على الخادم.');
            }
            $upload = $this->gateway->uploadMedia($integration, $path, 'application/pdf', $filename);
            if (! $upload->ok) {
                return $upload;
            }
            $attachment->forceFill(['provider_media_id' => $upload->messageId])->save();
        }

        return ['type' => 'document', 'id' => (string) $attachment->provider_media_id, 'filename' => $filename];
    }

    /** Upload the file once (its WhatsApp id is kept for a retry), then send it. */
    private function deliverMedia(TenantIntegration $integration, Message $message): GatewayResult
    {
        $attachment = $message->attachments()->first();
        if (! $attachment) {
            return GatewayResult::failed('no_file', 'لا ملف مرفق بالرسالة.');
        }
        if (! $attachment->provider_media_id) {
            $path = $this->media->absolutePath($attachment);
            if ($path === null) {
                return GatewayResult::failed('no_file', 'الملف غير موجود على الخادم.');
            }
            $upload = $this->gateway->uploadMedia($integration, $path, (string) $attachment->mime, (string) ($attachment->filename ?: basename($path)));
            if (! $upload->ok) {
                return $upload;
            }
            $attachment->forceFill(['provider_media_id' => $upload->messageId])->save();
        }

        return $this->gateway->sendMedia($integration, (string) $message->to_phone, $attachment->kind, (string) $attachment->provider_media_id, $message->body, $attachment->filename);
    }

    /**
     * What a send says about the connection itself: a message Meta accepted proves it (the development log driver
     * proves nothing); a refused token, a wrong number id or a blocked account is shown on the integrations screen.
     * Errors about one message (a template, a recipient) say nothing about the connection and are left out.
     */
    private function recordHealth(?TenantIntegration $integration, GatewayResult $result): void
    {
        if (! $integration?->exists) {
            return;
        }
        if ($result->ok) {
            if (! str_starts_with((string) $result->messageId, 'log.')) {
                $integration->markVerified();
            }

            return;
        }
        if (in_array($result->errorCode, self::CONNECTION_ERRORS, true)) {
            $integration->markFailed('رفضت Meta الإرسال (رمز '.$result->errorCode.'): '.$result->errorMessage);
        }
    }
}
