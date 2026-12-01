<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Finance\Services\CreditNoteService;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\Supplier;
use App\Modules\Inventory\Models\SupplierBill;
use App\Modules\Inventory\Models\SupplierPayment;
use App\Modules\Inventory\Services\PosService;
use App\Modules\Inventory\Services\SupplierBillService;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Services\PayrollService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The reports against a realistic month of operations, every figure worked out by hand.
 *
 * October: one membership paid in cash at 23:50 on the 31st (Muscat time) — October's money, not November's.
 * November (the Khoud branch for one membership and one salary):
 *   membership B 25 by card · membership C 40 cash at Khoud · a PT package 60 cash · a shop sale 2×10 less 2 discount = 18
 *   cash · an invoice of 50 paid 20 (30 still owed) · an invoice of 40 paid, then a credit note of 10 refunded in cash
 *   · an invoice of 15 voided · a draft of 99 (in no report) · an expense of 12 · a supplier bill of 100 approved, 60 paid
 *   · November's payroll (400 main + 300 Khoud) approved and paid.
 */
class ReportsAccuracyTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private Tenant $club;

    private User $owner;

    private Branch $khoud;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-10-01 09:00:00');
        $this->club = $this->club();
        $this->owner = $this->owner($this->club);
        $this->actingAs($this->owner);
        $this->fundAccounts($this->club);
        $this->khoud = $this->asTenant($this->club, fn () => Branch::create(['name' => 'فرع الخوض', 'is_active' => true]));
        $this->scenario();
        $this->at('2026-11-20 12:00:00');
    }

    private function at(string $muscat): void
    {
        $this->travelTo(CarbonImmutable::parse($muscat, 'Asia/Muscat'));
    }

    private function scenario(): void
    {
        $club = $this->club;
        $plan = fn (string $price) => $this->plan($club, ['price' => $price]);
        $sell = function (string $price, string $method, array $options = []) use ($club, $plan) {
            $member = $this->member($club);

            return $this->asTenant($club, function () use ($member, $plan, $price, $method, $options) {
                $membership = app(MembershipService::class)->sell($member, $plan($price), $options + ['invoice_message' => false]);
                app(PaymentService::class)->record($membership->invoice()->first(), $membership->total, $method, ['reference' => 'T-1']);

                return $membership;
            });
        };

        // The last day of October, ten minutes before midnight in Muscat.
        $this->at('2026-10-31 23:50:00');
        $sell('30.000', 'cash');

        $this->at('2026-11-03 10:00:00');
        $sell('25.000', 'card');
        $sell('40.000', 'cash', ['branch_id' => $this->khoud->id]);
        $this->asTenant($club, function () {
            $member = $this->member($this->club);
            $package = PtPackage::create(['name' => 'PT 4', 'sessions_count' => 4, 'session_minutes' => 60, 'price' => 60, 'validity_days' => 60]);
            app(PaidSales::class)->pt($member, $package, null, ['method' => 'cash']);

            $product = Product::create(['name' => 'Bottle', 'price' => 10, 'track_stock' => false]);
            app(PosService::class)->checkout([['product_id' => $product->id, 'quantity' => 2]], 'cash', null, 2);

            $invoices = app(InvoiceService::class);
            $partial = $invoices->issue(null, [['description' => 'Locker', 'unit_price' => 50]], ['type' => 'other'], 'شركة');
            app(PaymentService::class)->record($partial, '20', 'cash');

            $refunded = $invoices->issue(null, [['description' => 'Event', 'unit_price' => 40]], ['type' => 'other'], 'عميل');
            app(PaymentService::class)->record($refunded, '40', 'cash');
            app(CreditNoteService::class)->issue($refunded->fresh(), '10', 'خصم', ['method' => 'cash']);

            $invoices->void($invoices->issue(null, [['description' => 'Mistake', 'unit_price' => 15]], ['type' => 'other'], 'عميل'), 'خطأ');
            // A payment entered by mistake and cancelled: the invoice of 5 is owed again, nothing was collected.
            $wrong = $invoices->issue(null, [['description' => 'Towel', 'unit_price' => 5]], ['type' => 'other'], 'عميل');
            app(PaymentService::class)->cancel(app(PaymentService::class)->record($wrong, '5', 'cash'), 'خطأ');
            $invoices->draft(null, [['description' => 'Draft', 'unit_price' => 99]], ['type' => 'other'], 'مسودة');
        });

        $this->at('2026-11-05 10:00:00');
        $cash = $this->asTenant($club, fn () => app(ChartOfAccounts::class)->account('cash'));
        $bank = $this->asTenant($club, fn () => app(ChartOfAccounts::class)->account('bank'));
        $this->post(route('club.expenses.store'), ['description' => 'كهرباء', 'amount' => '12', 'expense_date' => '2026-11-05', 'payment_method' => 'cash', 'account_id' => $cash->id])->assertSessionHasNoErrors();
        $supplier = $this->asTenant($club, fn () => Supplier::create(['name' => 'مورد', 'is_active' => true]));
        $this->post(route('club.purchases.bills.store'), ['supplier_id' => $supplier->id, 'reference' => 'S-1', 'issue_date' => '2026-11-05', 'subtotal' => '100', 'approve' => true])->assertSessionHasNoErrors();
        $bill = $this->asTenant($club, fn () => SupplierBill::sole());
        $this->post(route('club.purchases.bills.pay', $bill), ['account_id' => $bank->id, 'amount' => '60', 'paid_on' => '2026-11-05'])->assertSessionHasNoErrors();
        $this->proveTransfers($club); // a bank transfer counts once its receipt is approved
        // A second supplier payment entered by mistake and reversed: the bill owes it again.
        $this->post(route('club.purchases.bills.pay', $bill), ['account_id' => $bank->id, 'amount' => '10', 'paid_on' => '2026-11-05'])->assertSessionHasNoErrors();
        $this->proveTransfers($club); // a bank transfer counts once its receipt is approved
        $this->asTenant($club, fn () => app(SupplierBillService::class)->reversePayment(SupplierPayment::latest('id')->first(), 'خطأ'));

        $this->at('2026-11-20 10:00:00');
        $this->asTenant($club, function () use ($cash) {
            Employee::create(['name' => 'سارة', 'basic_salary' => '400.000', 'status' => 'active', 'payment_method' => 'cash']);
            Employee::create(['name' => 'منى', 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash', 'branch_id' => $this->khoud->id]);
            $payroll = app(PayrollService::class);
            $run = $payroll->approve($payroll->open('2026-11'));
            // Paid once by mistake and voided, then paid again: one payout counts.
            $wrong = $payroll->pay($run, $run->items()->pluck('id')->all(), $cash, '2026-11-19')['payout'];
            $payroll->voidPayout($wrong, 'خطأ');
            $payroll->pay($run, $run->items()->pluck('id')->all(), $cash, '2026-11-20');
        });
    }

    /** @return array<string, mixed> */
    private function data(string $report, array $query = []): array
    {
        return $this->get(route('club.reports.show', ['report' => $report] + $query + ['branch' => 'all']))->assertOk()->viewData('page')['props']['data'];
    }

    /** @return array<string, mixed> each headline figure's current value (or previous) */
    private function figures(string $report, array $query, string $which = 'current'): array
    {
        $data = $this->data($report, $query);
        $comparison = $data['report']['comparison'] ?? $data['comparison'];

        return array_map(fn ($m) => is_numeric($m[$which]) ? (float) $m[$which] : $m[$which], $comparison);
    }

    /** @return array<string, float> a tabular report's figures by label */
    private function tabular(string $report, array $query = []): array
    {
        return collect($this->data($report, $query)['figures'])->mapWithKeys(fn ($f) => [$f['label'] => (float) $f['value']])->all();
    }

    private const NOVEMBER = ['from' => '2026-11-01', 'to' => '2026-11-30'];

    private const OCTOBER = ['from' => '2026-10-01', 'to' => '2026-10-31'];

    public function test_the_finance_report_matches_the_operations_of_each_month(): void
    {
        $nov = $this->figures('finance', self::NOVEMBER);
        // Collected: 25 + 40 + 60 + 18 + 20 + 40 − 10 refunded.
        $this->assertSame(193.0, $nov['revenue']);
        $this->assertSame(10.0, $nov['refunds']);
        $this->assertSame(10.0, $nov['credit_notes']);
        // Issued and not voided, after credit notes: 25 + 40 + 60 + 18 + 50 + (40 − 10) + 5; the void and the draft are not in it.
        $this->assertSame(228.0, $nov['invoiced']);
        // Earned in the books: the same 228 (the voided one in and out); expenses 12 + purchases 100 + salaries 700.
        $this->assertSame(228.0, $nov['earned']);
        $this->assertSame(812.0, $nov['expenses']);
        $this->assertSame(-584.0, $nov['net']);
        // The shop sale as the sales report has it: 2 × 10 less the 2 discount (it was 20 before the fix).
        $this->assertSame(18.0, $nov['product_sales']);

        $data = $this->data('finance', self::NOVEMBER)['report'];
        $this->assertSame(193.0, round(array_sum(array_column($data['trend'], 'amount')), 3), 'the days add up to the total');
        $this->assertSame(193.0, round(array_sum(array_column($data['revenue_by_method'], 'amount')), 3), 'the methods add up to the total');
        $this->assertSame(['membership' => 65.0, 'pt' => 60.0, 'other' => 50.0, 'pos' => 18.0], collect($data['revenue_by_type'])->pluck('amount', 'key')->all());
        $this->assertSame(['cash' => 168.0, 'card' => 25.0], collect($data['revenue_by_method'])->pluck('amount', 'key')->all());

        // October: only the membership paid at 23:50 on the 31st.
        $oct = $this->figures('finance', self::OCTOBER);
        $this->assertSame([30.0, 30.0, 30.0, 0.0], [$oct['revenue'], $oct['invoiced'], $oct['earned'], $oct['refunds']]);
        $this->assertSame(['date' => '2026-10-31', 'amount' => 30.0], collect($this->data('finance', self::OCTOBER)['report']['trend'])->last());
    }

    public function test_comparing_a_whole_month_with_the_month_before_takes_all_of_it(): void
    {
        $previous = $this->figures('finance', self::NOVEMBER + ['compare' => 'month'], 'previous');
        // October 1–31, not October 1–30 (which left out the payment of the 31st).
        $this->assertSame(30.0, $previous['revenue']);
        $range = $this->data('finance', self::NOVEMBER + ['compare' => 'month'])['report']['range'];
        $this->assertSame(['2026-10-01', '2026-10-31'], [$range['previous_from'], $range['previous_to']]);

        // The «last month» preset compared by month: September 1–30 (no overflow into October).
        $this->at('2026-12-01 09:00:00');
        $range = $this->data('finance', ['range' => 'last_month', 'compare' => 'month'])['report']['range'];
        $this->assertSame(['2026-11-01', '2026-11-30', '2026-10-01', '2026-10-31'], [$range['from'], $range['to'], $range['previous_from'], $range['previous_to']]);

        // By year, a February of 28 days against a leap February: all 29 days of it.
        $range = $this->data('finance', ['from' => '2029-02-01', 'to' => '2029-02-28', 'compare' => 'year'])['report']['range'];
        $this->assertSame(['2028-02-01', '2028-02-29'], [$range['previous_from'], $range['previous_to']]);
    }

    public function test_the_branch_filter_splits_the_figures_and_the_branches_add_up(): void
    {
        $main = $this->asTenant($this->club, fn () => Branch::where('is_main', true)->value('id'));
        $khoud = $this->figures('finance', self::NOVEMBER + ['branch' => $this->khoud->id]);
        $this->assertSame([40.0, 40.0], [$khoud['revenue'], $khoud['invoiced']]);
        $home = $this->figures('finance', self::NOVEMBER + ['branch' => $main]);
        $this->assertSame([153.0, 188.0], [$home['revenue'], $home['invoiced']]);

        $branches = collect($this->data('branches', self::NOVEMBER)['branches'])->keyBy('id');
        $this->assertSame(40.0, (float) $branches[$this->khoud->id]['comparison']['revenue']['current']);
        $this->assertSame(153.0, (float) $branches[$main]['comparison']['revenue']['current']);
        $this->assertSame(1, $branches[$this->khoud->id]['comparison']['memberships_sold']['current']);

        // Payroll: each branch its own staff's lines.
        $this->assertSame(300.0, $this->figures('payroll', self::NOVEMBER + ['branch' => $this->khoud->id])['net']);
        $this->assertSame(400.0, $this->figures('payroll', self::NOVEMBER + ['branch' => $main])['net']);
        $this->assertSame(300.0, $this->figures('payouts', self::NOVEMBER + ['branch' => $this->khoud->id])['paid']);
    }

    public function test_sales_members_and_statements_agree_with_the_finance_report(): void
    {
        $sales = $this->figures('sales', self::NOVEMBER);
        $this->assertSame([18.0, 1.0, 0.0], [$sales['total'], $sales['count'], $sales['voided_count']]);
        $this->assertSame(0.0, $this->figures('sales', self::OCTOBER)['count']);

        $members = $this->figures('members', self::NOVEMBER);
        $this->assertSame(2.0, $members['new_memberships'], 'B and C; the PT package is not a membership');
        $this->assertSame(1.0, $this->figures('members', self::OCTOBER)['new_memberships'], 'A, activated at 23:50 on the 31st');
        $plans = $this->data('members', self::NOVEMBER)['report']['plans'];
        $this->assertSame(65.0, round(array_sum(array_column($plans, 'revenue')), 3));

        $income = $this->data('statements', self::NOVEMBER)['income'];
        $this->assertSame(['228.000', '812.000', '-584.000'], [$income['total_revenue'], $income['total_expenses'], $income['net']]);

        // The money accounts: 203 received less the 10 refunded, the 12 expense, 60 to the supplier and 700 of salaries
        // (the cancelled payment, the reversed supplier payment and the voided payout each in and out).
        $this->assertSame(-579.0, $this->figures('movement', self::NOVEMBER)['net']);
    }

    public function test_payroll_payouts_dues_tax_and_suppliers(): void
    {
        $payroll = $this->figures('payroll', self::NOVEMBER);
        $this->assertSame([1.0, 700.0, 0.0, 700.0, 700.0, 0.0], [$payroll['runs'], $payroll['gross'], $payroll['deductions'], $payroll['net'], $payroll['paid'], $payroll['unpaid']]);
        $this->assertSame(0.0, $this->figures('payroll', self::OCTOBER)['runs']);
        $this->assertSame(PayrollRun::PAID, $this->data('payroll', self::NOVEMBER)['run']['status']);

        $payouts = $this->figures('payouts', self::NOVEMBER);
        $this->assertSame([700.0, 1.0, 2.0], [$payouts['paid'], $payouts['payouts'], $payouts['employees']]);
        $this->assertSame('0.000', $this->data('payouts', self::NOVEMBER)['waiting']);

        $dues = $this->data('dues');
        $this->assertSame([35.0, 2], [(float) $dues['total'], $dues['count']], '30 left of 50 and the 5 whose payment was cancelled; not the void, not the draft');

        $tax = $this->tabular('tax', self::NOVEMBER);
        $this->assertSame([0.0, 0.0], [$tax['صافي الضريبة المستحقة للفترة'], $tax['فرق المستندات عن الدفاتر']]);

        $suppliers = $this->tabular('supplier-dues');
        $this->assertSame([40.0, 1.0], [$suppliers['المستحق للموردين'], $suppliers['السندات المفتوحة']]);
        $this->assertSame(100.0, $this->tabular('purchases', self::NOVEMBER)['إجمالي المشتريات']);
        $suppliers = $this->tabular('suppliers', self::NOVEMBER);
        $this->assertSame([100.0, 60.0, 40.0], [$suppliers['السندات المعتمدة'], $suppliers['المدفوع'], $suppliers['المستحق اليوم']], 'the reversed payment is not paid');
    }
}
