<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\FinanceReports;
use App\Modules\Inventory\Models\Supplier;
use App\Modules\Inventory\Models\SupplierBill;
use App\Modules\Inventory\Models\SupplierPayment;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\PayrollPayout;
use App\Modules\Payroll\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A bank transfer is proved before it counts (owner's decision, 2026-12-01): salaries and supplier payments from a
 * bank account wait for the transfer receipt and then for approval; only then are they posted and paid. Cash is paid
 * at once, as before.
 */
class TransferReceiptsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function bank(Tenant $club): string
    {
        return $this->asTenant($club, fn () => app(FinanceReports::class)->balanceOf('bank'));
    }

    private function approvedRun(Tenant $club): PayrollRun
    {
        $this->asTenant($club, fn () => Employee::create(['name' => 'سارة', 'basic_salary' => '400.000', 'status' => 'active']));
        $this->actingAs($this->owner($club))->post(route('club.payroll.store'), ['month' => now()->format('Y-m')])->assertSessionHasNoErrors();
        $run = $this->asTenant($club, fn () => PayrollRun::firstOrFail());
        $this->actingAs($this->owner($club))->post(route('club.payroll.approve', $run))->assertSessionHasNoErrors();

        return $run;
    }

    public function test_salaries_by_bank_transfer_are_paid_only_after_the_receipt_and_the_approval(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $run = $this->approvedRun($club);
        $item = $this->asTenant($club, fn () => $run->items()->sole());
        $bankId = $this->asTenant($club, fn () => app(ChartOfAccounts::class)->account('bank')->id);
        $before = $this->bank($club);

        $this->actingAs($this->owner($club))->post(route('club.payroll.pay', $run), ['items' => [$item->id], 'account_id' => $bankId, 'paid_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $payout = $this->asTenant($club, fn () => PayrollPayout::sole());
        $this->assertSame(PayrollPayout::AWAITING_RECEIPT, $payout->status);
        $this->assertNull($item->fresh()->paid_at, 'not paid before the receipt');
        $this->assertSame($before, $this->bank($club), 'nothing posted');

        // The same salary cannot be asked for twice while it waits.
        $this->actingAs($this->owner($club))->post(route('club.payroll.pay', $run), ['items' => [$item->id], 'account_id' => $bankId, 'paid_on' => today()->toDateString()])->assertSessionHasErrors();

        // No approval without a receipt.
        $this->actingAs($this->owner($club))->post(route('club.payroll.payouts.approve', $payout))->assertSessionHasErrors('receipt');

        $this->actingAs($this->owner($club))->post(route('club.payroll.payouts.attach-receipt', $payout), ['receipt' => UploadedFile::fake()->image('transfer.jpg')])->assertSessionHasNoErrors();
        $payout->refresh();
        $this->assertSame(PayrollPayout::PENDING_APPROVAL, $payout->status);
        Storage::disk('local')->assertExists($payout->receipt_path);
        $this->assertNull($item->fresh()->paid_at);

        $this->actingAs($this->owner($club))->post(route('club.payroll.payouts.approve', $payout))->assertSessionHasNoErrors();
        $this->assertSame(PayrollPayout::APPROVED, $payout->fresh()->status);
        $this->assertNotNull($item->fresh()->paid_at);
        $this->assertSame(PayrollRun::PAID, $run->fresh()->status);
        $this->assertSame('-400.000', bcsub($this->bank($club), $before, 3));
        $this->actingAs($this->owner($club))->get(route('club.payroll.payouts.receipt', $payout))->assertOk();
    }

    public function test_cash_salaries_are_paid_at_once_and_a_waiting_transfer_can_be_cancelled(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $run = $this->approvedRun($club);
        $item = $this->asTenant($club, fn () => $run->items()->sole());
        [$cash, $bank] = $this->asTenant($club, fn () => [app(ChartOfAccounts::class)->account('cash')->id, app(ChartOfAccounts::class)->account('bank')->id]);

        $this->actingAs($this->owner($club))->post(route('club.payroll.pay', $run), ['items' => [$item->id], 'account_id' => $bank, 'paid_on' => today()->toDateString(),
            'receipt' => UploadedFile::fake()->create('transfer.pdf', 50, 'application/pdf')])->assertSessionHasNoErrors();
        $payout = $this->asTenant($club, fn () => PayrollPayout::sole());
        $this->assertSame(PayrollPayout::PENDING_APPROVAL, $payout->status, 'the receipt sent with the request');

        $this->actingAs($this->owner($club))->post(route('club.payroll.payouts.void', $payout), ['reason' => 'حساب خاطئ'])->assertSessionHasNoErrors();
        $this->assertNull($item->fresh()->payroll_payout_id);

        $this->actingAs($this->owner($club))->post(route('club.payroll.pay', $run), ['items' => [$item->id], 'account_id' => $cash, 'paid_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->assertNotNull($item->fresh()->paid_at);
        $this->assertSame(PayrollPayout::APPROVED, $this->asTenant($club, fn () => PayrollPayout::latest('id')->first()->status));
    }

    public function test_a_supplier_transfer_is_taken_off_the_bill_only_once_its_receipt_is_approved(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $this->actingAs($this->owner($club));
        $supplier = $this->asTenant($club, fn () => Supplier::create(['name' => 'مورد المياه']));
        $this->post(route('club.purchases.bills.store'), ['supplier_id' => $supplier->id, 'reference' => 'F-1', 'issue_date' => today()->toDateString(), 'subtotal' => 100, 'approve' => true])->assertSessionHasNoErrors();
        [$bill, $bank] = $this->asTenant($club, fn () => [SupplierBill::sole(), app(ChartOfAccounts::class)->account('bank')->id]);

        $this->post(route('club.purchases.bills.pay', $bill), ['account_id' => $bank, 'amount' => 100, 'paid_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $payment = $this->asTenant($club, fn () => SupplierPayment::sole());
        $this->assertSame(SupplierPayment::AWAITING_RECEIPT, $payment->status);
        $this->assertSame('0.000', $bill->fresh()->paid_total);
        // The rest is already asked for: no second payment for it.
        $this->post(route('club.purchases.bills.pay', $bill), ['account_id' => $bank, 'amount' => 1, 'paid_on' => today()->toDateString()])->assertSessionHasErrors('amount');

        $this->post(route('club.purchases.payments.approve', $payment))->assertSessionHasErrors('receipt');
        $this->post(route('club.purchases.payments.attach-receipt', $payment), ['receipt' => UploadedFile::fake()->image('r.png')])->assertSessionHasNoErrors();
        $this->post(route('club.purchases.payments.approve', $payment))->assertSessionHasNoErrors();
        $this->assertSame(SupplierPayment::APPROVED, $payment->fresh()->status);
        $this->assertSame('100.000', $bill->fresh()->paid_total);
        $this->assertSame(SupplierBill::APPROVED, $bill->fresh()->status);
    }
}
