<?php

namespace App\Core\Notifications;

use App\Core\Papers\PaperFormat;
use App\Core\Support\ClubTime;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Models\User;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Documents\Models\BusinessDocument;
use App\Modules\Documents\Models\DocumentAlert;
use App\Modules\Finance\Models\CreditNote;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FixedAsset;
use App\Modules\Finance\Models\FixedAssetAlert;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\RecurringExpenseDue;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\ConversationAccess;
use App\Modules\Messaging\Services\TemplateCatalog;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\PaymentReview;
use App\Modules\Website\Models\ContactMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What goes into the bell, and to whom — the events of the club's own screens, worded once. A user tied to a
 * branch hears only of their branch's documents, orders, payments and memberships (BranchContext::allows()).
 *
 * | event                                   | who                                   | handled when                     |
 * |-----------------------------------------|---------------------------------------|----------------------------------|
 * | a document alert (expiry threshold)     | documents.view, if they may see it    | acknowledged, or renewed         |
 * | a website order                         | orders.manage, of the order's branch  | prepared, delivered or cancelled |
 * | a payment waiting for confirmation      | payments.confirm                      | confirmed or rejected            |
 * | an online payment that failed           | invoices.view                         | —                                |
 * | online money left as credit (late, or   | payments.refund, of its branch        | the credit is applied or paid    |
 * | over what the invoice still owed)       |                                       | back in full                     |
 * | memberships ending within 7 days (daily)| memberships.view                      | —                                |
 * | an integration error (once a day)       | integrations.manage                   | the next successful check        |
 * | a contact-form message                  | website.messages, website.manage      | marked read                      |
 * | a website sign-up paying at the desk    | memberships.sell, of her branch       | she is sold a membership         |
 * | a WhatsApp message (once a day per chat)| whoever may see the chat               | the chat is opened               |
 * | a finance record not in the books       | accounting.view, of its branch        | it reaches the books (the sync)  |
 * | a recurring bill coming, due, late      | expenses.manage, of the bill's branch | paid («دُفع») or skipped         |
 * | a timetable class left out: its trainer | classes.manage, of the slot's branch  | —                                |
 * | has a PT session then                   |                                       |                                  |
 * | a fixed asset's warranty ending or its  | assets.manage, of the asset's branch  | a maintenance recorded, retired  |
 * | maintenance due (daily, once each)      |                                       |                                  |
 */
final class StaffAlerts
{
    public function __construct(private readonly StaffNotifier $notifier, private readonly TenantContext $tenants, private readonly BranchContext $branches) {}

    public function documentAlert(DocumentAlert $alert): void
    {
        $document = $alert->document ?? BusinessDocument::find($alert->document_id);
        if (! $document) {
            return;
        }
        $days = $document->daysLeft();
        $this->notifier->notify('documents.view', 'document-alert:'.$alert->id, 'document',
            $days === null || $days < 0 ? 'انتهى المستند «'.$document->name.'»' : 'المستند «'.$document->name.'» ينتهي '.($days === 0 ? 'اليوم' : 'خلال '.$days.' يوم'),
            route('club.business-documents.index', ['view' => $days !== null && $days < 0 ? 'expired' : 'expiring']),
            fn (User $u) => $document->isVisibleTo($u) && $this->branches->allows($u, $document->owningBranchId()));
    }

    public function order(Sale $sale): void
    {
        $this->notifier->notify('orders.manage', 'order:'.$sale->id, 'order',
            'طلب جديد من الموقع '.$sale->number.($sale->customer_name ? ' — '.$sale->customer_name : ''),
            route('club.sales.show', $sale),
            fn (User $u) => $this->branches->allows($u, $sale->owningBranchId()));
    }

    public function pendingPayment(Payment $payment): void
    {
        $payment->loadMissing('invoice:id,number,customer_name');
        $this->notifier->notify('payments.confirm', 'payment-pending:'.$payment->id, 'payment',
            'دفعة بانتظار التأكيد: '.PaperFormat::money($payment->amount, $payment->currency ?: 'OMR').($payment->invoice?->customer_name ? ' — '.$payment->invoice->customer_name : ''),
            route('club.payments.index', ['status' => Payment::PENDING]),
            fn (User $u) => $this->branches->allows($u, $payment->owningBranchId()));
    }

    public function paymentFailed(PaymentIntent $intent): void
    {
        $intent->loadMissing('invoice:id,number,branch_id');
        if (! $intent->invoice) {
            return;
        }
        $this->notifier->notify('invoices.view', 'payment-failed:'.$intent->id, 'payment',
            'لم يكتمل دفع إلكتروني للفاتورة '.$intent->invoice->number,
            route('club.invoices.show', $intent->invoice_id),
            fn (User $u) => $this->branches->allows($u, $intent->invoice->owningBranchId()));
    }

    /**
     * Money a gateway confirmed that its invoice no longer took — a website order cancelled before Paymob's
     * confirmation came, an invoice voided or paid at the desk meanwhile — is the customer's credit. Someone who may
     * pay it back is told, once per payment (a repeated callback records no new payment).
     */
    public function gatewayCredit(Payment $payment, ?string $holdReason = null): void
    {
        $payment->loadMissing('invoice:id,number,customer_name');
        $order = Sale::where('invoice_id', $payment->invoice_id)->where('source', Sale::WEBSITE)->where('status', Sale::CANCELLED)->value('number');
        // Held for review: whoever may apply it (payments.record) or pay it back (payments.refund) is told — each acts by
        // their own permission.
        $this->notifier->notify($holdReason !== null ? ['payments.record', 'payments.refund'] : 'payments.refund', 'payment-credit:'.$payment->id, 'payment',
            ($holdReason !== null
                ? 'دفعة إلكترونية مؤكدة محجوزة للمراجعة'.($order ? ' (الطلب '.$order.' أُلغي)' : '').' على الفاتورة '.$payment->invoice?->number
                    .' — '.(Payment::HOLD_REASONS[$holdReason] ?? $holdReason)
                : ($order ? 'دفعة إلكترونية وصلت بعد إلغاء الطلب '.$order : 'دفعة إلكترونية لم تُطبَّق على الفاتورة '.$payment->invoice?->number))
                .': '.PaperFormat::money($payment->credit_amount, $payment->currency ?: 'OMR').' رصيد دائن للعميل'
                .($payment->invoice?->customer_name ? ' — '.$payment->invoice->customer_name : '')
                .match (true) {
                    $holdReason === null => '. خصّصه لفاتورة أو رُدّه.',
                    $holdReason === 'invoice_closed' => '. لم يُفعَّل شيء: خصّصه لفاتورة أخرى للعميل أو رُدّه، مع سبب.',
                    default => '. لم يُفعَّل شيء: خصّصه لفاتورته أو رُدّه، مع سبب.',
                },
            route('club.invoices.show', $payment->invoice_id),
            fn (User $u) => $this->branches->allows($u, $payment->owningBranchId()));
    }

    /**
     * Paymob confirmed money that did not match its invoice (PaymentReview): whoever reviews such payments
     * (payments.review — the owner, or whom the owner grants it by name) is told what was expected, what came, the
     * references to find it at Paymob and why it was not recorded. Nothing was recorded or activated.
     */
    public function paymentReview(PaymentReview $review): void
    {
        $review->loadMissing('invoice:id,number', 'intent:id,reference');
        // In rials as on every screen (QA ADM-07); a currency Paymob named that is not one of ours keeps its code.
        $received = $review->received() !== null ? trim(PaperFormat::money($review->received(), $review->received_currency ?? '')) : 'غير معروف';
        // Within the alert's 300 characters, what to look for first: the invoice, the two amounts, why, the references.
        // A review handed over for «pending» and then confirmed with a mismatch is told again, under its new reason.
        $this->notifier->notify('payments.review', 'payment-review:'.$review->id.':'.$review->reason, 'payment',
            match ($review->reason) {
                'pending' => 'عملية Paymob على الفاتورة '.$review->invoice?->number.' قيد التنفيذ لدى البنك منذ يوم دون نتيجة: '.PaperFormat::money($review->expected(), $review->expected_currency)
                    .'. عملية Paymob '.$review->transaction_id.'، المرجع '.$review->intent?->reference
                    .'. تحقق منها في لوحة Paymob؛ لا تُفتح صفحة دفع ثانية للفاتورة حتى تُحسم.',
                'error' => 'دفعة Paymob مؤكدة ومطابقة على الفاتورة '.$review->invoice?->number.' بمبلغ '.PaperFormat::money($review->expected(), $review->expected_currency)
                    .' تعذّر تسجيلها بسبب خطأ في النظام. عملية Paymob '.$review->transaction_id.'، المرجع '.$review->intent?->reference
                    .'. لم يُسجَّل مبلغ ولم يُفعَّل شيء؛ تُسجَّل تلقائيًا إن أعادت Paymob الإشعار، وإلا فراجعها.',
                default => 'دفعة Paymob مؤكدة لا تطابق الفاتورة '.$review->invoice?->number
                    .': المطلوب '.PaperFormat::money($review->expected(), $review->expected_currency).'، المستلم '.$received
                    .'. '.(PaymentReview::REASONS[$review->reason] ?? $review->reason)
                    .'. عملية Paymob '.$review->transaction_id.'، المرجع '.$review->intent?->reference
                    .'. لم يُسجَّل مبلغ ولم يُفعَّل شيء.',
            },
            route('club.invoices.show', $review->invoice_id),
            fn (User $u) => $this->branches->allows($u, $review->owningBranchId()));
    }

    /** Once a day: how many memberships end within a week — for each recipient, in their own branch when tied to one. */
    public function membershipsExpiring(?CarbonImmutable $today = null): void
    {
        $today ??= CarbonImmutable::today();
        $counts = [];
        $count = function (?int $branch) use (&$counts, $today): int {
            return $counts[$branch ?? 0] ??= $this->branches->narrow(Membership::expiringWithin(7, $today), $branch)->count();
        };

        foreach ([null, ...User::ofTenant($this->tenants->require()->id)->whereNotNull('branch_id')->distinct()->pluck('branch_id')->all()] as $branch) {
            $n = $count($branch);
            if ($n === 0) {
                continue;
            }
            $this->notifier->notify('memberships.view', 'memberships-expiring:'.$today->toDateString().':'.($branch ?? 'all'), 'membership',
                $n === 1 ? 'اشتراك واحد ينتهي خلال 7 أيام' : $n.' اشتراكات تنتهي خلال 7 أيام',
                route('club.memberships.index', ['filter' => 'expiring']),
                fn (User $u) => ($u->branch_id ? (int) $u->branch_id : null) === $branch);
        }
    }

    public function integrationError(TenantIntegration $integration): void
    {
        $names = [TenantIntegration::PAYMOB => ['Paymob', 'club.integrations.paymob'], TenantIntegration::WHATSAPP => ['WhatsApp Business', 'club.integrations.whatsapp']];
        [$name, $route] = $names[$integration->provider] ?? [$integration->provider, 'club.integrations.index'];
        $this->notifier->notify('integrations.manage', 'integration-error:'.$integration->provider.':'.today()->toDateString(), 'integration',
            'خطأ في ربط '.$name.': '.$integration->last_error, route($route));
    }

    /**
     * Paymob took the club's money through a payment method whose integration number is not saved (Apple Pay on
     * 2026-12-20 and 22): the payment goes on as any other (its signed order is the club's), and whoever manages the
     * integrations is told, once per number, to save it so the checkout offers that method itself.
     */
    public function unlistedPaymobIntegration(string $integrationId, ?string $method = null): void
    {
        $this->notifier->notify('integrations.manage', 'paymob-unlisted-integration:'.$integrationId, 'integration',
            'وصلت دفعة Paymob عبر رقم تكامل غير محفوظ في الإعدادات ('.$integrationId.($method ? '، '.$method : '').'). أضيفي الرقم في إعدادات Paymob ← وسائل الدفع.',
            route('club.integrations.paymob'));
    }

    public function contact(ContactMessage $message): void
    {
        $this->notifier->notify(['website.messages', 'website.manage'], 'contact:'.$message->id, 'contact',
            'رسالة جديدة من '.$message->name.' عبر نموذج التواصل', route('club.website.messages'));
    }

    /**
     * She signed up on the website (or from the WhatsApp assistant's link) and pays at the desk (WEB-01): nothing is sold
     * until she pays, so whoever sells memberships is told who she is and what she chose. Handled once she is sold one
     * (websiteSignupSold). The reception screen lists such sign-ups too (ReceptionController).
     */
    public function websiteSignup(Member $member, string $plan, ?string $coupon = null): void
    {
        $this->notifier->notify('memberships.sell', 'website-signup:'.$member->id, 'membership',
            'تسجيل من الموقع بانتظار الدفع في الاستقبال: '.$member->full_name.' — باقة «'.$plan.'»'.(filled($coupon) ? ' بكود الخصم '.$coupon : ''),
            route('club.members.show', $member),
            fn (User $u) => $this->branches->allows($u, $member->branch_id ? (int) $member->branch_id : null));
    }

    /** She was sold a membership: her sign-up no longer waits for the desk. */
    public function websiteSignupSold(int $memberId): void
    {
        $this->notifier->resolve('website-signup:'.$memberId);
    }

    public function inbox(Conversation $conversation): void
    {
        $who = $conversation->contact_name ?: ($conversation->member?->full_name ?? '…'.substr((string) $conversation->phone, -4));
        // Only whoever may see the chat: everyone with every chat, or the one it is assigned to.
        $this->notifier->notify(['whatsapp.view_all', 'whatsapp.view_assigned'], 'inbox:'.$conversation->id.':'.today()->toDateString(), 'inbox',
            'رسالة واتساب جديدة من '.$who, route('club.whatsapp.index', ['c' => $conversation->id]),
            fn ($user) => app(ConversationAccess::class)->canView($user, $conversation));
    }

    /**
     * An invoice, payment, credit note or expense whose posting failed: the record stands and the books miss it until
     * it is posted (accounting:sync, daily, retries). Said once per record, in the record's own club.
     */
    public function unposted(Model $record): void
    {
        [$type, $what] = match (true) {
            $record instanceof Invoice => ['invoice', 'الفاتورة '.$record->number],
            $record instanceof Payment => ['payment', 'الدفعة '.($record->receipt_number ?? '#'.$record->id)],
            $record instanceof CreditNote => ['credit_note', 'الإشعار الدائن '.$record->number],
            $record instanceof Expense => ['expense', 'المصروف '.$record->number],
            $record instanceof GiftMembership => ['gift', 'الهدية '.$record->number],
            default => [null, null],
        };
        if (! $type) {
            return;
        }

        $send = fn () => $this->notifier->notify('accounting.view', 'ledger:'.$type.':'.$record->getKey(), 'ledger',
            'لم يُقيَّد '.$what.' في الدفاتر بعد، وتُعاد المحاولة في المزامنة الليلية',
            route('club.finance.journal'),
            fn (User $u) => $this->branches->allows($u, $record->branch_id ? (int) $record->branch_id : null));

        $this->tenants->id() === (int) $record->tenant_id ? $send() : $this->tenants->run(Tenant::findOrFail($record->tenant_id), $send);
    }

    /**
     * A recurring bill's due (2026-12-11): whoever manages expenses, in the bill's branch, once per stage — coming
     * (its reminder window), today, late. Put away when it is paid or skipped (RecurringExpenses).
     */
    public function recurringExpenseDue(RecurringExpenseDue $due, string $stage, CarbonImmutable $today): void
    {
        $item = $due->item;
        $amount = ($item->amount_varies ? 'المتوقع نحو ' : '').PaperFormat::money($due->expected_amount, $this->tenants->require()->currency ?: 'OMR');
        $days = (int) $today->diffInDays($due->due_on);
        $text = match ($stage) {
            'soon' => 'موعد دفع «'.$item->name.'» '.match (true) {
                $days === 1 => 'غدًا',
                $days === 2 => 'بعد يومين',
                $days <= 10 => 'بعد '.$days.' أيام',
                default => 'بعد '.$days.' يومًا',
            }.' ('.$due->due_on->toDateString().') — '.$amount,
            'today' => 'يستحق اليوم دفع «'.$item->name.'» — '.$amount,
            default => 'متأخر: دفع «'.$item->name.'» كان مستحقًا في '.$due->due_on->toDateString().' — '.$amount,
        };
        $this->notifier->notify('expenses.manage', 'recurring-expense:'.$due->id.':'.$stage, 'expense', $text,
            route('club.recurring-expenses.index'),
            fn (User $u) => $this->branches->allows($u, $item->branch_id ? (int) $item->branch_id : null));
    }

    /**
     * A gift's WhatsApp message did not reach its recipient (#192): whoever issues gifts or may correct the number and
     * send it again, in the gift's branch. Once per attempt; the paid gift itself is left as it is.
     */
    public function giftUndelivered(GiftMembership $gift, string $reason, bool $uncertain = false): void
    {
        $this->notifier->notify(['gifts.manage', 'gifts.create'], 'gift-whatsapp:'.$gift->id.':'.$gift->whatsapp_attempts, 'membership',
            $uncertain
                // #203: it may have arrived; never said not to.
                ? 'نتيجة إرسال رسالة الهدية '.$gift->number.' غير مؤكدة: قد تكون وصلت المستلمة. تأكد منها قبل إعادة الإرسال.'
                : 'لم تصل رسالة الهدية '.$gift->number.' إلى واتساب المستلمة'.($reason !== '' ? ': '.$reason : '.'),
            route('club.gifts.show', $gift),
            fn (User $u) => $this->branches->allows($u, $gift->branch_id ? (int) $gift->branch_id : null));
    }

    /**
     * A WhatsApp message to a member did not reach her (the number is not on WhatsApp, WhatsApp refused it…): whoever
     * may correct her number, in her branch, with WhatsApp's reason in plain words. Once per message; never for a
     * campaign (its report counts them).
     */
    public function whatsappUndelivered(Message $message): void
    {
        if ($message->direction !== 'outbound' || $message->campaign_id) {
            return;
        }
        $member = $message->member_id ? Member::find($message->member_id) : null;
        // A customer without a member file is reached by an invoice's number (a payment link): told on the invoice.
        $invoice = ! $member && $message->related_type === 'invoice' ? Invoice::find($message->related_id) : null;
        if (! $member && ! $invoice) {
            return;
        }
        $what = TemplateCatalog::label((string) $message->template_key) ?? 'رسالة واتساب';
        $who = $member?->full_name ?? (string) $invoice->customer_name;
        $branch = $member?->branch_id ?? $invoice?->branch_id;
        $this->notifier->notify(['members.manage', 'whatsapp.view_all', 'invoices.view'], 'wa-failed:'.$message->id, 'inbox',
            'لم تصل «'.$what.'» إلى '.$who.' ('.$message->to_phone.'): '.Message::failureReason($message->error_code, $message->error_message),
            $member ? route('club.members.show', $member) : route('club.invoices.show', $invoice),
            fn (User $u) => $this->branches->allows($u, $branch ? (int) $branch : null));
    }

    /** Meta refused, paused or disabled a message: it is not sent until it is fixed and approved again. */
    public function whatsappTemplateStopped(MessageTemplate $template): void
    {
        $what = TemplateCatalog::label($template->key) ?? $template->name;
        $state = ['rejected' => 'رفضت', 'paused' => 'أوقفت مؤقتًا', 'disabled' => 'عطّلت'][$template->status] ?? 'أوقفت';
        $this->notifier->notify('whatsapp.manage_templates', 'wa-template:'.$template->id.':'.$template->status.':'.now()->format('YmdHi'), 'integration',
            $state.' Meta رسالة «'.$what.'»، فلا تُرسل حتى تُعدَّل وتُعتمد'.($template->rejection_reason ? ': '.$template->rejection_reason : '.'),
            route('club.settings.whatsapp-messages'));
    }

    /**
     * CLS-02: the timetable's run left a class out, because its trainer has a personal-training session then (booked
     * after the slot was saved). Whoever manages classes, in the slot's branch, may move one of the two. Once per class.
     */
    public function classSkipped(ClassSchedule $schedule, CarbonImmutable $startsAt, PtSession $pt): void
    {
        $schedule->loadMissing('program:id,name', 'trainer:id,name');
        $this->notifier->notify('classes.manage', 'class-skipped:'.$schedule->id.':'.$startsAt->format('YmdHi'), 'class',
            'لم تُنشأ حصة «'.($schedule->program?->name ?? 'حصة').'» يوم '.ClubTime::day($startsAt).' الساعة '.ClubTime::clock($startsAt)
            .' ('.$startsAt->format('Y/m/d').'): المدرب'.($schedule->trainer ? ' «'.$schedule->trainer->name.'»' : '').' لديه جلسة تدريب شخصي في وقتها ('
            .$pt->starts_at->format('H:i').'–'.$pt->ends_at->format('H:i').'). انقل الجلسة لتُنشأ الحصة تلقائيًا، أو أضف الحصة في موعد آخر.',
            route('club.sessions.index', ['week' => $startsAt->toDateString()]),
            fn (User $u) => $this->branches->allows($u, $schedule->branch_id ? (int) $schedule->branch_id : null));
    }

    /**
     * A fixed asset's warranty ending (30, 7 days) or its maintenance due (7 days, today, overdue): whoever manages
     * assets, in the asset's branch. Once per alert (FixedAssetAlert); a maintenance recorded settles its own.
     */
    public function assetAlert(FixedAssetAlert $alert): void
    {
        $asset = $alert->asset ?? FixedAsset::find($alert->fixed_asset_id);
        if (! $asset) {
            return;
        }
        $what = '«'.$asset->name.'» ('.$asset->number.')';
        $text = $alert->kind === FixedAssetAlert::WARRANTY
            ? 'ضمان '.$what.' ينتهي '.($alert->days_left <= 0 ? 'اليوم' : 'خلال '.self::days($alert->days_left)).' — '.$alert->due_on->format('Y/m/d')
            : 'صيانة '.$what.' '.match (true) {
                $alert->days_left < 0 => 'متأخرة منذ '.$alert->due_on->format('Y/m/d'),
                $alert->days_left === 0 => 'مستحقة اليوم',
                default => 'مستحقة خلال '.self::days($alert->days_left).' — '.$alert->due_on->format('Y/m/d'),
            };
        $this->notifier->notify('assets.manage', 'asset:'.$asset->id.':'.$alert->kind.':'.$alert->due_on->toDateString().':'.$alert->threshold, 'asset',
            $text, route('club.fixed-assets.show', $asset),
            fn (User $u) => $this->branches->allows($u, $asset->owningBranchId()));
    }

    /** «يوم واحد»، «يومين»، «7 أيام»، «30 يومًا» (as the panel's dayCount). */
    private static function days(int $n): string
    {
        return match (true) {
            $n === 1 => 'يوم واحد',
            $n === 2 => 'يومين',
            $n >= 3 && $n <= 10 => $n.' أيام',
            default => $n.' يومًا',
        };
    }

    /** The records the bell said were not in the books and that are now (the sync posted them, or a later save did). */
    public function settleLedger(): void
    {
        StaffNotification::query()->unread()->where('key', 'like', 'ledger:%')->distinct()->pluck('key')->each(function (string $key) {
            [, $type, $id] = explode(':', $key) + [null, null, null];
            if (JournalEntry::where(['source_type' => $type, 'source_id' => (int) $id])->exists()) {
                $this->notifier->resolve($key);
            }
        });
    }

    /**
     * Re-check what is still open and make sure it is in the bell (a repeat changes nothing): the safety net behind
     * the events, and the first fill after an upgrade. Read notifications older than 90 days are removed.
     */
    public function sync(): int
    {
        $before = StaffNotification::count();

        DocumentAlert::with('document')->whereNull('acknowledged_at')->whereHas('document', fn ($q) => $q->where('status', 'active'))
            ->each(fn (DocumentAlert $a) => $this->documentAlert($a));
        Sale::where('source', Sale::WEBSITE)->where('fulfillment', 'new')->whereNotIn('status', [Sale::CANCELLED, Sale::VOIDED])
            ->each(fn (Sale $s) => $this->order($s));
        Payment::with('invoice:id,number,customer_name')->where('status', Payment::PENDING)->each(fn (Payment $p) => $this->pendingPayment($p));
        $this->membershipsExpiring();

        StaffNotification::whereNotNull('read_at')->where('read_at', '<', now()->subDays(90))->delete();

        return max(0, StaffNotification::count() - $before);
    }
}
