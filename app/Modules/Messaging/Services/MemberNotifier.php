<?php

namespace App\Modules\Messaging\Services;

use App\Core\Support\ArabicCount;
use App\Core\Support\ClubTime;
use App\Core\Support\Money;
use App\Core\Tenancy\TenantContext;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Services\ShopSettings;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Payments\Models\PaymentLink;
use App\Modules\Payments\Services\OnlinePaymentService;
use App\Modules\Payments\Services\PaymentLinks;
use Carbon\CarbonInterface;

/**
 * Builds the values for each event and hands the message to WhatsAppService.
 * Keeps message wording decisions out of the gym and finance services.
 */
final class MemberNotifier
{
    public function __construct(
        private readonly WhatsAppService $whatsapp,
        private readonly TenantContext $tenants,
    ) {}

    public function welcome(Member $member): void
    {
        if (! $this->auto('member_welcome')) {
            return;
        }
        $this->whatsapp->queueTemplate($member, 'member_welcome', $this->base($member) + [
            'member_no' => $member->member_no,
        ], $member, 'welcome:'.$member->id);
    }

    public function invoiceIssued(Member $member, Invoice $invoice): void
    {
        if (! $invoice->isOpen() || Money::isZero($invoice->balance())) {
            return;
        }

        // Its own values, in the member's language; with a membership waiting on it, the message saying it starts once
        // the invoice is paid in full — each as Meta approved it, else the approved Arabic one. Once per invoice.
        app(InvoiceMessage::class)->automatic($member, $invoice);
    }

    /**
     * A reminder of a member's open invoice: before it is due (`before`) or after (`overdue`), `days` from the due date.
     * Each stage once per invoice (dedupe); one sent by hand at most once a day. Null when nothing was queued (WhatsApp off,
     * the invoice paid, not a member's, or already reminded); a skipped message (no consent, template not approved)
     * is returned with its reason.
     */
    public function duesReminder(Invoice $invoice, string $stage, int $days, bool $byHand = false): ?Message
    {
        $member = $invoice->billable;
        if (! $member instanceof Member || ! $invoice->isOpen() || Money::isZero($invoice->balance())) {
            return null;
        }

        $key = $stage === 'before' ? 'invoice_due_soon' : 'invoice_overdue';

        return $this->whatsapp->queueTemplate($member, $key, $this->base($member) + [
            'invoice_number' => $invoice->number,
            'amount' => $this->money($invoice->balance()),
            'due_date' => $invoice->due_date?->format('Y-m-d') ?? '',
            'days' => TemplateCatalog::countValue($key, 'days', $days),
            'payment_link' => $this->paymentLink($invoice),
        ], $invoice, $byHand ? 'dues:'.$invoice->id.':hand:'.today()->toDateString() : 'dues:'.$invoice->id.':'.$stage.':'.$days);
    }

    public function paymentReceived(Member $member, string $amount, string $receipt, int $paymentId, ?Invoice $invoice = null): void
    {
        if (! $this->auto('payment_received')) {
            return;
        }
        // The invoice paid in full and its template approved: the thanks carry the invoice itself, as a PDF.
        if ($invoice && $invoice->status === Invoice::PAID && MessageTemplate::where('key', 'invoice_paid')->first()?->isUsable()) {
            $this->invoicePdf($member, $invoice, 'payment:'.$paymentId);

            return;
        }
        $this->whatsapp->queueTemplate($member, 'payment_received', $this->base($member) + [
            'amount' => $this->money($amount),
            'receipt_number' => $receipt,
            'invoice_link' => $invoice ? $this->invoiceLink($invoice) : '',
        ], null, 'payment:'.$paymentId);
    }

    /**
     * The invoice as a PDF in a WhatsApp message (template invoice_paid): after it is paid, or again by hand from its
     * page. Null when it was not queued (the template not approved, no consent, already sent for this key).
     */
    public function invoicePdf(Member $member, Invoice $invoice, ?string $dedupeKey = null): ?Message
    {
        return $this->whatsapp->queueTemplate($member, 'invoice_paid', $this->base($member) + [
            'invoice_number' => (string) $invoice->number,
            'amount' => $this->money($invoice->paid_total),
        ], $invoice, $dedupeKey ?? 'invoice_pdf:'.$invoice->id.':'.now()->format('YmdHis'));
    }

    public function transferReceived(Member $member, string $amount, int $paymentId): void
    {
        $this->whatsapp->queueTemplate($member, 'transfer_received', $this->base($member) + [
            'amount' => $this->money($amount),
        ], null, 'transfer:'.$paymentId);
    }

    public function paymentFailed(Member $member, Invoice $invoice, int $intentId): void
    {
        if (! $invoice->isOpen()) {
            return;
        }

        $this->whatsapp->queueTemplate($member, 'payment_failed', $this->base($member) + [
            'amount' => $this->money($invoice->balance()),
            'payment_link' => $this->paymentLink($invoice),
        ], $invoice, 'payment_failed:'.$intentId);
    }

    /**
     * The class named as she booked it — its day and time before the change ($bookedAt), as the session is already
     * saved with the new ones — then what changed («الموعد الجديد …»).
     */
    public function classChanged(Booking $booking, string $change, int $version, ?CarbonInterface $bookedAt = null): void
    {
        $booking->loadMissing(['member', 'session.program']);
        $this->whatsapp->queueTemplate($booking->member, 'class_changed', $this->base($booking->member) + $this->bookingValues($booking, $bookedAt) + [
            'change' => $change,
        ], $booking, 'class_changed:'.$booking->id.':'.$version);
    }

    public function membershipFollowup(Membership $membership, int $days): void
    {
        if (! $this->auto('membership_followup')) {
            return;
        }
        $membership->loadMissing('member');
        $this->whatsapp->queueTemplate($membership->member, 'membership_followup', $this->base($membership->member) + [
            'renew_link' => $this->portalLink('portal.renew'),
        ], $membership, 'followup:'.$membership->id.':'.$days);
    }

    public function membershipActivated(Membership $membership): void
    {
        // Waiting for her first day (2026-12-10): announced when it starts, with its real dates (startOnActivation).
        if ($membership->isWaiting()) {
            return;
        }
        $membership->loadMissing('member');
        $member = $membership->member;
        // Paid only after its period had ended: the payment is for a past period, never announced as an active one.
        $key = match (true) {
            $membership->status === Membership::EXPIRED => 'membership_paid_after_end',
            $membership->kind === Membership::KIND_RENEWAL => 'membership_renewed',
            default => 'membership_activated',
        };
        $event = ['membership_paid_after_end' => 'payment_received', 'membership_renewed' => 'membership_renewed', 'membership_activated' => 'membership_activated'][$key];
        if (! $this->auto($event)) {
            return;
        }

        $this->whatsapp->queueTemplate($member, $key, $this->base($member) + $this->membershipValues($membership), $membership, 'activated:'.$membership->id);
    }

    public function membershipFrozen(Membership $membership): void
    {
        $membership->loadMissing('member');
        $this->whatsapp->queueTemplate($membership->member, 'membership_frozen', $this->base($membership->member) + $this->membershipValues($membership),
            $membership, 'frozen:'.$membership->id.':'.$membership->freezes_count);
    }

    public function membershipResumed(Membership $membership): void
    {
        $membership->loadMissing('member');
        $this->whatsapp->queueTemplate($membership->member, 'membership_resumed', $this->base($membership->member) + $this->membershipValues($membership),
            $membership, 'resumed:'.$membership->id.':'.$membership->freezes_count);
    }

    public function membershipExpiring(Membership $membership, int $daysLeft): void
    {
        if (! $this->auto('membership_expiring')) {
            return;
        }
        $membership->loadMissing('member');
        $this->whatsapp->queueTemplate($membership->member, 'membership_expiring', $this->base($membership->member) + $this->membershipValues($membership) + [
            'days_left' => TemplateCatalog::countValue('membership_expiring', 'days_left', $daysLeft),
            'renew_link' => $this->portalLink('portal.renew'),
        ], $membership, 'expiring:'.$membership->id.':'.$daysLeft);
    }

    /** On the last day of the membership (it ends tonight). */
    public function membershipExpiresToday(Membership $membership): void
    {
        if (! $this->auto('membership_expires_today')) {
            return;
        }
        $membership->loadMissing('member');
        $this->whatsapp->queueTemplate($membership->member, 'membership_expires_today', $this->base($membership->member) + $this->membershipValues($membership) + [
            'renew_link' => $this->portalLink('portal.renew'),
        ], $membership, 'expires_today:'.$membership->id);
    }

    public function membershipExpired(Membership $membership): void
    {
        if (! $this->auto('membership_expired')) {
            return;
        }
        $membership->loadMissing('member');
        $this->whatsapp->queueTemplate($membership->member, 'membership_expired', $this->base($membership->member) + [
            'renew_link' => $this->portalLink('portal.renew'),
        ], $membership, 'expired:'.$membership->id);
    }

    public function bookingConfirmed(Booking $booking): void
    {
        $booking->loadMissing(['member', 'session.program']);
        $this->whatsapp->queueTemplate($booking->member, 'booking_confirmed', $this->base($booking->member) + $this->bookingValues($booking),
            $booking, 'booking:'.$booking->id);
    }

    public function classReminder(Booking $booking): void
    {
        $booking->loadMissing(['member', 'session.program']);
        $this->whatsapp->queueTemplate($booking->member, 'class_reminder', $this->base($booking->member) + $this->bookingValues($booking),
            $booking, 'class_reminder:'.$booking->id);
    }

    public function bookingCancelled(Booking $booking, ?string $reason): void
    {
        $booking->loadMissing(['member', 'session.program']);
        $this->whatsapp->queueTemplate($booking->member, 'booking_cancelled', $this->base($booking->member) + $this->bookingValues($booking) + [
            'reason' => $reason ?: '—',
        ], $booking, 'booking_cancelled:'.$booking->id);
    }

    /**
     * A personal-training or nutrition package paid and activated (PtService::activate): its sessions and how long it
     * runs, each said in words when there are none («دون جلسات متابعة», «دون تاريخ انتهاء»).
     */
    public function ptPackageActivated(PtSubscription $subscription): void
    {
        if (! $this->auto('pt_package_activated')) {
            return;
        }
        $subscription->loadMissing('member');
        $sessions = (int) $subscription->sessions_total;
        $this->whatsapp->queueTemplate($subscription->member, 'pt_package_activated', $this->base($subscription->member) + [
            'package_name' => (string) PtPackage::withTrashed()->whereKey($subscription->pt_package_id)->value('name'),
            'sessions' => $sessions > 0 ? ArabicCount::sessions($sessions) : 'دون جلسات متابعة',
            'valid_until' => $subscription->expires_on ? 'حتى '.$subscription->expires_on->format('Y/m/d') : 'دون تاريخ انتهاء',
        ], $subscription, 'pt_activated:'.$subscription->id);
    }

    /**
     * A session with a coach or a nutritionist: booked, reminded before it (gym:class-reminders), or cancelled. One
     * text for both services; the kind of session and the coach's name are its values. Staff notes are never sent.
     *
     * @param  'booked'|'reminder'|'cancelled'  $moment
     */
    public function ptSession(PtSession $session, string $moment): void
    {
        $key = 'pt_session_'.$moment;
        if (! $this->auto($key)) {
            return;
        }
        $session->loadMissing(['member', 'trainer', 'subscription']);
        $nutrition = PtPackage::withTrashed()->whereKey($session->subscription?->pt_package_id)->first()?->serviceKind() === 'nutrition';
        $this->whatsapp->queueTemplate($session->member, $key, $this->base($session->member) + [
            'session_kind' => $nutrition ? 'جلسة المتابعة الغذائية' : 'جلسة التدريب الشخصي',
            'coach_name' => (string) ($session->trainer?->name ?: ($nutrition ? 'أخصائية التغذية' : 'المدربة')),
            'date' => ClubTime::day($session->starts_at),
            'time' => ClubTime::clock($session->starts_at),
        ], $session, 'pt_'.$moment.':'.$session->id);
    }

    /**
     * A website order staff marked ready to collect: to its member (signed in when ordering), or to the one member the
     * number belongs to. A number of nobody's gets nothing: no consent to message it is held.
     */
    public function orderReady(Sale $sale): void
    {
        if (! $this->auto('order_ready')) {
            return;
        }
        $member = $sale->customer_type === 'member' ? Member::find($sale->customer_id) : null;
        $member ??= $sale->customer_phone ? app(Conversations::class)->matchMember((string) $sale->customer_phone) : null;
        if (! $member) {
            return;
        }
        $note = trim((string) preg_replace('/\s+/u', ' ', (string) ShopSettings::of($this->tenants->require())['pickup_note']));
        $this->whatsapp->queueTemplate($member, 'order_ready', $this->base($member) + [
            'order_number' => (string) $sale->number,
            'pickup_note' => $note !== '' ? mb_substr($note, 0, 200) : 'استقبال النادي',
        ], $sale, 'order_ready:'.$sale->id);
    }

    /** @return array<string, string> */
    private function base(Member $member): array
    {
        return [
            'member_name' => explode(' ', trim($member->full_name))[0] ?: $member->full_name,
            'club_name' => $this->tenants->require()->name,
        ];
    }

    /** @return array<string, string> */
    private function membershipValues(Membership $membership): array
    {
        return [
            'plan_name' => (string) ($membership->plan_snapshot['name'] ?? ''),
            'starts_on' => $membership->starts_on->format('Y/m/d'),
            'ends_on' => $membership->ends_on->format('Y/m/d'),
        ];
    }

    /**
     * The class, its day and its time in Arabic in the club's time zone («الأربعاء 16 ديسمبر», «7:00 م»).
     *
     * @return array<string, string>
     */
    private function bookingValues(Booking $booking, ?CarbonInterface $at = null): array
    {
        $at ??= $booking->session->starts_at;

        return [
            'class_name' => $booking->session->program->name,
            'date' => ClubTime::day($at),
            'time' => ClubTime::clock($at),
        ];
    }

    private function money(string $amount): string
    {
        return number_format((float) $amount, 3).' '.$this->tenants->require()->currency;
    }

    /**
     * The online pay page when the club takes online payments; otherwise the invoice page (no dead pay button). With
     * payment links, the live one's address; once they all ended, the invoice page, which says why it is not payable
     * online (payPageOrNull).
     */
    public function paymentLink(Invoice $invoice): string
    {
        if (! app(OnlinePaymentService::class)->available()) {
            return $this->invoiceLink($invoice);
        }

        return $this->payPageOrNull($invoice) ?? $this->invoiceLink($invoice);
    }

    /**
     * Where the invoice is paid online (owner's decision, 2026-11-20: the invoice's message follows its live link): the
     * current payment link's address while it runs; the invoice's pay page when it never had a link (as before); null
     * when its link is cancelled or past its time — no link is made by a message.
     */
    public function payPageOrNull(Invoice $invoice): ?string
    {
        $link = PaymentLink::currentFor($invoice->id);
        if ($link !== null) {
            return $link->opensCheckout() ? app(PaymentLinks::class)->url($link) : null;
        }

        return route('site.pay.show', ['club' => $this->tenants->require()->slug, 'token' => $invoice->public_token]);
    }

    public function invoiceLink(Invoice $invoice): string
    {
        return route('site.invoice', ['club' => $this->tenants->require()->slug, 'token' => $invoice->public_token]);
    }

    private function portalLink(string $route): string
    {
        return route($route, ['club' => $this->tenants->require()->slug]);
    }

    /** Is this automatic notice switched on for the club (WhatsAppAutomation)? */
    private function auto(string $event): bool
    {
        $tenant = $this->tenants->get();

        return ! $tenant || WhatsAppAutomation::on($tenant, $event);
    }
}
