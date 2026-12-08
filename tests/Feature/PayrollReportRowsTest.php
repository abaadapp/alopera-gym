<?php

namespace Tests\Feature;

use App\Core\Support\Money;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\PayrollItem;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The payroll report's sheet adds up (QA ADM-02): each line shows every part of her pay — basic, allowances, overtime,
 * commission and bonus, less deductions — so the columns make the net, on the screen and in the exported file.
 */
class PayrollReportRowsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_each_line_shows_commission_and_bonus_and_adds_up_to_its_net(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->actingAs($owner);
        $this->fundAccounts($club);

        $this->asTenant($club, function () use ($club) {
            $trainer = Trainer::create(['name' => 'نورة', 'is_active' => true]);
            Employee::create(['name' => 'نورة', 'trainer_id' => $trainer->id, 'basic_salary' => '300.000', 'status' => 'active', 'training_commission' => '10']);
            $package = PtPackage::create(['name' => 'تدريب 8 جلسات', 'sessions_count' => 8, 'price' => '100.000', 'service' => 'training']);
            app(PaidSales::class)->pt($this->member($club), $package, $trainer, ['method' => 'cash']);

            $payroll = app(PayrollService::class);
            $run = $payroll->open(now()->format('Y-m'));
            $payroll->updateItem($run->items()->sole(), ['allowances' => '20', 'overtime' => '5', 'bonuses' => '15', 'bonus_notes' => 'تميّز', 'deductions' => '7', 'deduction_notes' => 'تأخير']);
            $payroll->approve($run->fresh());
        });
        $item = $this->asTenant($club, fn () => PayrollItem::sole());
        // 300 + 20 + 5 + 10 (10% of 100) + 15 − 7.
        $this->assertSame(['10.000', '15.000', '343.000'], [$item->commission, $item->bonuses, $item->net]);

        $this->get(route('club.reports.show', ['report' => 'payroll']))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('data.run.status', PayrollRun::APPROVED)
            ->where('data.items.0.commission', '10.000')->where('data.items.0.bonuses', '15.000')
            ->where('data.items.0', function ($row) {
                $row = collect($row)->all();
                $sum = Money::sub(Money::add($row['basic'], $row['allowances'], $row['overtime'], $row['commission'], $row['bonuses']), $row['deductions']);

                return Money::cmp($sum, $row['net']) === 0 && $row['net'] === '343.000';
            }));

        // The exported sheet: the same columns, and its row adds up.
        $csv = $this->get(route('club.reports.export', ['report' => 'payroll', 'format' => 'csv']))->streamedContent();
        $rows = array_map(fn ($line) => str_getcsv($line, escape: '\\'), preg_split('/\r?\n/', preg_replace('/^\xEF\xBB\xBF/', '', $csv)));
        $headIndex = collect($rows)->search(fn ($r) => ($r[0] ?? null) === 'المسيرة' && ($r[1] ?? null) === 'الموظف');
        $this->assertNotFalse($headIndex, 'the salaries sheet is in the file');
        $head = $rows[$headIndex];
        $line = collect(array_slice($rows, $headIndex + 1))->first(fn ($r) => ($r[1] ?? null) === 'نورة');
        $this->assertNotNull($line);
        $col = function (string $label) use ($head, $line) {
            $i = collect($head)->search(fn ($h) => $h === $label || str_starts_with($h, $label.' ('));
            $this->assertNotFalse($i, "column {$label}");

            return $line[$i];
        };
        $this->assertSame(['10.000', '15.000'], [$col('العمولة'), $col('المكافأة')]);
        $sum = Money::sub(Money::add($col('الأساسي'), $col('البدلات'), $col('الإضافي'), $col('العمولة'), $col('المكافأة')), $col('الخصومات'));
        $this->assertSame('343.000', $sum);
        $this->assertSame('343.000', Money::normalize($col('الصافي')));
    }
}
