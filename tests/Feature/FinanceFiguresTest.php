<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Papers\InvoicePaper;
use App\Modules\Finance\Services\CashShifts;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Models\Supplier;
use App\Modules\Inventory\Models\SupplierBill;
use App\Modules\Inventory\Models\SupplierPayment;
use App\Modules\Inventory\Services\PosService;
use App\Modules\Inventory\Services\SupplierBillService;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\PayrollCommission;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Reports\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The figures the club reads must add up, wherever they are shown (finance audit before handover, 2026-12-05).
 */
class FinanceFiguresTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private Tenant $club;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-10 10:00:00');
        $this->club = $this->club();
        $this->owner = $this->owner($this->club);
        $this->actingAs($this->owner);
        $this->fundAccounts($this->club);
    }

    private function at(string $muscat): void
    {
        $this->travelTo(CarbonImmutable::parse($muscat, 'Asia/Muscat'));
    }

    public function test_a_package_paid_after_its_months_payroll_was_approved_earns_in_the_next_run(): void
    {
        [$trainer] = $this->asTenant($this->club, function () {
            $trainer = Trainer::create(['name' => 'نورة', 'is_active' => true]);
            Employee::create(['name' => 'نورة', 'trainer_id' => $trainer->id, 'basic_salary' => '300.000', 'status' => 'active', 'training_commission' => '10']);

            return [$trainer];
        });
        $this->post(route('club.payroll.store'), ['month' => '2026-11'])->assertSessionHasNoErrors();
        $november = $this->asTenant($this->club, fn () => PayrollRun::sole());
        $this->post(route('club.payroll.approve', $november))->assertSessionHasNoErrors();

        // Paid on 25 November, after November's run was approved.
        $this->at('2026-11-25 10:00:00');
        $this->asTenant($this->club, function () use ($trainer) {
            $package = PtPackage::create(['name' => 'تدريب 8 جلسات', 'sessions_count' => 8, 'price' => '100.000', 'service' => 'training']);
            app(PaidSales::class)->pt($this->member($this->club), $package, $trainer, ['method' => 'cash']);
        });

        $this->at('2026-12-02 10:00:00');
        $this->post(route('club.payroll.store'), ['month' => '2026-12'])->assertSessionHasNoErrors();
        $december = $this->asTenant($this->club, fn () => PayrollRun::where('id', '!=', $november->id)->sole());
        $item = $this->asTenant($this->club, fn () => $december->items()->sole());
        $this->assertSame('10.000', $item->commission);
        $this->assertSame('310.000', $item->net);
        $this->asTenant($this->club, fn () => $this->assertSame(1, PayrollCommission::count()));
    }

    public function test_a_transfer_counts_in_the_month_it_was_confirmed_as_in_the_books(): void
    {
        $this->at('2026-11-30 20:00:00');
        $payment = $this->asTenant($this->club, function () {
            $invoice = app(InvoiceService::class)->issue(null, [['description' => 'Locker', 'unit_price' => 30]], ['type' => 'other'], 'شركة');

            return app(PaymentService::class)->record($invoice, '30', 'bank_transfer', ['reference' => 'TR-1']);
        });
        $this->at('2026-12-02 09:00:00');
        $this->asTenant($this->club, fn () => app(PaymentService::class)->confirm($payment->fresh()));

        $reports = app(ReportService::class);
        $nov = [CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30')->endOfDay()];
        $dec = [CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31')->endOfDay()];
        $this->asTenant($this->club, function () use ($reports, $nov, $dec) {
            $this->assertSame('0.000', $reports->collected(...$nov));
            $this->assertSame('30.000', $reports->collected(...$dec));
            // The ledger dates it the same way.
            $this->assertSame('2026-12-02', JournalEntry::where('source_type', 'payment')->where('source_event', 'receive')->sole()->entry_date->toDateString());
        });
    }

    public function test_products_add_up_to_the_sale_after_the_discount_on_the_whole_sale(): void
    {
        $this->asTenant($this->club, function () {
            $a = Product::create(['name' => 'Bottle', 'price' => 3, 'track_stock' => false]);
            $b = Product::create(['name' => 'Towel', 'price' => 10, 'track_stock' => false]);
            // 3 + 10 = 13, less 5: the first line (3) goes to zero, the second takes the remaining 2.
            $sale = app(PosService::class)->checkout([['product_id' => $a->id, 'quantity' => 1], ['product_id' => $b->id, 'quantity' => 1]], 'cash', null, 5);
            $this->assertSame('8.000', $sale->fresh()->total);

            $lines = Sale::netLines(Sale::whereKey($sale->id))->orderBy('i.id')->get();
            $this->assertSame(['0.000', '8.000'], $lines->map(fn ($l) => Money::normalize($l->net_total))->all());

            $report = app(ReportService::class)->period(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));
            $this->assertEqualsCanonicalizing([0.0, 8.0], array_column($report['products'], 'revenue'));
        });
    }

    public function test_the_printed_invoice_lists_what_its_paid_figure_is_made_of(): void
    {
        [$first, $second] = $this->asTenant($this->club, function () {
            $invoices = app(InvoiceService::class);
            $member = $this->member($this->club);
            $first = $invoices->issue($member, [['description' => 'Locker', 'unit_price' => 10]], ['type' => 'other']);
            $second = $invoices->issue($member, [['description' => 'Towel', 'unit_price' => 6]], ['type' => 'other']);
            // A transfer of 15 on a 10 invoice: 10 applied, 5 the member's credit, then 4 of it applied to the second.
            $transfer = app(PaymentService::class)->record($first, '10', 'cash');
            $over = Payment::create([
                'invoice_id' => $first->id, 'payer_type' => $member->getMorphClass(), 'payer_id' => $member->id, 'kind' => 'payment',
                'method' => 'cash', 'status' => Payment::COMPLETED, 'amount' => '5.000', 'credit_amount' => '5.000', 'currency' => 'OMR', 'paid_at' => now(),
            ]);
            app(PaymentService::class)->allocate($over, $second, '4');

            return [$first->fresh(), $second->fresh()];
        });

        $sum = function ($invoice): string {
            $doc = $this->asTenant($this->club, fn () => InvoicePaper::document($invoice, ['show_payments' => true], $this->club));
            $panel = collect($doc['panels'] ?? [])->firstWhere('caption', 'المدفوعات');
            $this->assertNotNull($panel);

            return Money::add('0', ...array_map(fn ($r) => str_replace([',', '− '], ['', '-'], $r['value']), $panel['rows']));
        };
        $this->assertSame($first->paid_total, $sum($first));   // 10, not 10 + 5
        $this->assertSame($second->paid_total, $sum($second)); // 4, from the member's credit
        $this->assertSame('4.000', $second->paid_total);
    }

    public function test_a_supplier_payment_from_a_drawer_whose_shift_is_closed_is_not_reversed(): void
    {
        $cash = $this->asTenant($this->club, fn () => app(ChartOfAccounts::class)->account('cash'));
        $shift = $this->asTenant($this->club, fn () => app(CashShifts::class)->open($cash, '0', $this->owner));
        $supplier = $this->asTenant($this->club, fn () => Supplier::create(['name' => 'مورد', 'is_active' => true]));
        $this->post(route('club.purchases.bills.store'), ['supplier_id' => $supplier->id, 'reference' => 'S-1', 'issue_date' => '2026-11-10', 'subtotal' => '100', 'approve' => true])->assertSessionHasNoErrors();
        $bill = $this->asTenant($this->club, fn () => SupplierBill::sole());
        $this->post(route('club.purchases.bills.pay', $bill), ['account_id' => $cash->id, 'amount' => '20', 'paid_on' => '2026-11-10'])->assertSessionHasNoErrors();

        $this->at('2026-11-10 18:00:00');
        $this->asTenant($this->club, function () use ($shift) {
            $summary = app(CashShifts::class)->summary($shift->fresh());
            app(CashShifts::class)->close($shift->fresh(), $summary['expected'], null, $this->owner);
        });

        $this->expectException(BusinessRuleException::class);
        $this->asTenant($this->club, fn () => app(SupplierBillService::class)->reversePayment(SupplierPayment::sole(), 'خطأ'));
    }

    public function test_an_amount_too_large_to_hold_is_refused_not_wrapped(): void
    {
        $this->assertSame('999999999.999', Money::normalize('999999999.999'));
        $this->expectException(\InvalidArgumentException::class);
        Money::toMinor('18446744073709555.712');
    }
}
