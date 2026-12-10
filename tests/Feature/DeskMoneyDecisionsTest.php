<?php

namespace Tests\Feature;

use App\Modules\Accounting\Services\FinanceReports;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Two of the owner's decisions on money at the desk (2026-12-09):
 *
 * - FIN-11: the customers' credit balances (money received and not yet applied to an invoice, the ledger's «أرصدة
 *   العملاء الدائنة») are a figure of their own on the invoices page, beside «مستحق ردّه للعملاء», never mixed into it.
 * - A bank transfer waiting for approval travels with its invoice to every payment dialog at the desk (the invoice's
 *   page, the member's file, reception), so the dialog can warn before cash or a card is taken. A warning: the
 *   payment itself is recorded as before.
 */
class DeskMoneyDecisionsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_customer_credit_balances_are_their_own_figure_read_from_the_ledger_account(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->actingAs($owner);
        $issue = fn (string $price) => $this->asTenant($club, fn () => app(InvoiceService::class)->issue(null, [['description' => 'خدمة', 'unit_price' => $price]], ['type' => 'other'], 'عميل'));
        $first = $issue('50');
        $second = $issue('30');

        // A transfer waits; the desk takes cash meanwhile; the transfer is then confirmed: it is the customer's credit.
        $transfer = $this->asTenant($club, function () use ($first) {
            $transfer = app(PaymentService::class)->record($first, '50', 'bank_transfer', ['reference' => 'TR-9']);
            app(PaymentService::class)->record($first->fresh(), '50', 'cash');

            return app(PaymentService::class)->confirm($transfer->fresh());
        });
        $this->assertSame('50.000', $transfer->fresh()->credit_amount);

        $totals = fn () => $this->get(route('club.invoices.index'))->assertOk()->viewData('page')['props']['totals'];
        $this->assertSame(['0.000', '50.000'], [$totals()['refund_due'], $totals()['customer_credit']], 'apart from what is owed back on invoices');
        $this->assertSame('50.000', $this->asTenant($club, fn () => app(FinanceReports::class)->balanceOf('customer_credits')), 'the ledger account says the same');

        // Part of it applied to the customer's other invoice: what is left, on the page and in the books.
        $this->asTenant($club, fn () => app(PaymentService::class)->allocate($transfer->fresh(), $second, '20'));
        $this->assertSame('30.000', $totals()['customer_credit']);
        $this->assertSame('30.000', $this->asTenant($club, fn () => app(FinanceReports::class)->balanceOf('customer_credits')));

        // Reception collects without the figures: none of them reach her.
        $this->actingAs($this->staff($club, 'reception'))->get(route('club.invoices.index'))->assertOk()->assertInertia(fn ($page) => $page->where('totals', null));
    }

    public function test_a_transfer_waiting_for_approval_travels_with_its_invoice_to_each_payment_dialog(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->actingAs($owner);
        $member = $this->member($club);
        $plan = $this->plan($club, ['price' => 40]);
        $invoice = $this->asTenant($club, fn () => app(MembershipService::class)->sell($member, $plan)->invoice);
        $reception = $this->staff($club, 'reception');

        // Nothing waits yet.
        $this->actingAs($reception)->get(route('club.invoices.show', $invoice))->assertInertia(fn ($page) => $page->where('invoice.pending_transfer', null));

        $this->asTenant($club, fn () => app(PaymentService::class)->record($invoice, '25', 'bank_transfer', ['reference' => 'TR-1']));
        $this->asTenant($club, fn () => app(PaymentService::class)->record($invoice->fresh(), '15', 'bank_transfer', ['reference' => 'TR-2']));
        $waiting = ['amount' => '40.000', 'count' => 2];

        $this->actingAs($reception)->get(route('club.invoices.show', $invoice))->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoice.pending_transfer', $waiting));
        $this->actingAs($reception)->get(route('club.members.show', $member))->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoices.0.id', $invoice->id)->where('invoices.0.pending_transfer', $waiting));
        $this->actingAs($reception)->get(route('club.reception'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('pendingPayments.0.invoice_id', $invoice->id)->where('pendingPayments.0.pending_transfer', $waiting));

        // A warning, not a block: cash is still taken, and the transfers keep waiting for finance.
        $this->actingAs($reception)->post(route('club.payments.store', $invoice), ['amount' => '40', 'method' => 'cash', 'client_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($invoice) {
            $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
            $this->assertSame(2, Payment::where('invoice_id', $invoice->id)->where('status', Payment::PENDING)->count());
        });

        // A rejected or confirmed transfer no longer waits.
        $this->asTenant($club, fn () => Payment::where('invoice_id', $invoice->id)->where('status', Payment::PENDING)->get()->each(fn (Payment $p) => app(PaymentService::class)->confirm($p)));
        $this->actingAs($reception)->get(route('club.invoices.show', $invoice))->assertInertia(fn ($page) => $page->where('invoice.pending_transfer', null));
    }
}
