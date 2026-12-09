<?php

namespace Tests\Feature;

use App\Models\StaffNotification;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Gym\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * What the panel says about money is in its own words (QA batch 5a): an amount in an alert is written in rials as on
 * every screen (ADM-07), and a bank transfer waiting for confirmation promises a membership only on an invoice that
 * sells one (FIN-12).
 */
class FinanceWordingTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function transfer(Invoice $invoice, string $amount)
    {
        $owner = $this->owner($invoice->tenant);

        return $this->actingAs($owner)->post(route('club.payments.store', $invoice), ['amount' => $amount, 'method' => 'bank_transfer', 'reference' => 'TR-1', 'client_key' => (string) Str::uuid()]);
    }

    public function test_a_transfer_waiting_for_confirmation_is_announced_in_rials(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $invoice = $this->asTenant($club, fn () => app(InvoiceService::class)->issue(null, [['description' => 'خدمة', 'unit_price' => '1220']], ['type' => 'other'], 'عميل'));

        $this->transfer($invoice, '1220')->assertSessionHasNoErrors();

        $alert = StaffNotification::withoutGlobalScopes()->where('user_id', $owner->id)->where('key', 'like', 'payment-pending:%')->sole();
        $this->assertStringContainsString('1,220.000 ر.ع', $alert->text);
        $this->assertStringNotContainsString('OMR', $alert->text);
    }

    public function test_a_transfer_promises_a_membership_only_on_an_invoice_that_sells_one(): void
    {
        $club = $this->club();
        $other = $this->asTenant($club, fn () => app(InvoiceService::class)->issue(null, [['description' => 'خدمة', 'unit_price' => '20']], ['type' => 'other'], 'عميل'));
        $membership = $this->asTenant($club, fn () => app(MembershipService::class)->sell($this->member($club), $this->plan($club))->invoice);

        $this->transfer($other, '20')->assertSessionHas('success', 'تم تسجيل التحويل بانتظار تأكيد المالية.');
        $this->transfer($membership, $membership->total)->assertSessionHas('success', 'تم تسجيل التحويل بانتظار تأكيد المالية. يتم تفعيل الاشتراك بعد التأكيد.');
    }
}
