<?php

namespace App\Modules\Messaging\Listeners;

use App\Modules\Finance\Events\PaymentRecorded;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Events\MembershipActivated;
use App\Modules\Gym\Events\MembershipCancelled;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Messaging\Services\OwnerAlerts;
use Illuminate\Events\Dispatcher;

/**
 * Subscriptions and money as they happen, to the owner's own WhatsApp (OwnerAlerts, owner's decision 2026-12-01):
 * a membership sold, renewed or changed once it is active (paid), one cancelled, and every payment received.
 */
final class SendOwnerAlerts
{
    public function __construct(private readonly OwnerAlerts $alerts) {}

    public function subscribe(Dispatcher $events): array
    {
        return [
            MembershipActivated::class => 'onActivated',
            MembershipCancelled::class => 'onCancelled',
            PaymentRecorded::class => 'onPayment',
        ];
    }

    public function onActivated(MembershipActivated $e): void
    {
        $m = $e->membership;
        $title = match ($m->kind) {
            Membership::KIND_RENEWAL => 'تجديد اشتراك',
            Membership::KIND_UPGRADE => 'انتقال لباقة أعلى',
            default => 'اشتراك جديد',
        };
        $this->alerts->send('subscriptions', 'membership:'.$m->id.':active', $title, $this->who($m).' — '.($m->plan_snapshot['name'] ?? '').' حتى '.$m->ends_on->toDateString().'.');
    }

    public function onCancelled(MembershipCancelled $e): void
    {
        $m = $e->membership;
        if ($m->cancel_reason === 'upgraded') {
            return; // the change of plan is announced by the new period
        }
        $this->alerts->send('subscriptions', 'membership:'.$m->id.':cancelled', 'إلغاء اشتراك', $this->who($m).' — '.($m->plan_snapshot['name'] ?? '').($m->cancel_reason ? ' (السبب: '.$m->cancel_reason.')' : '').'.');
    }

    public function onPayment(PaymentRecorded $e): void
    {
        $p = $e->payment;
        if ($p->status !== Payment::COMPLETED || $p->kind !== 'payment') {
            return;
        }
        $invoice = $p->invoice_id ? Invoice::find($p->invoice_id) : null;
        $who = $p->payer_type === 'member' ? Member::find($p->payer_id)?->full_name : $invoice?->customer_name;
        $this->alerts->send('sales', 'payment:'.$p->id, 'دفعة مستلمة',
            number_format((float) $p->amount, 3).' '.($invoice?->currency ?? '').' — '.(Payment::METHOD_LABELS[$p->method] ?? $p->method)
            .($who ? ' — '.$who : '').($invoice ? ' — فاتورة '.$invoice->number : '').'.');
    }

    private function who(Membership $m): string
    {
        return (string) (Member::find($m->member_id)?->full_name ?? '');
    }
}
