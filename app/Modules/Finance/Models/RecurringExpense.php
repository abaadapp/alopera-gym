<?php

namespace App\Modules\Finance\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use App\Core\Tenancy\OwnedByBranch;
use App\Models\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A bill the club pays on a schedule (2026-12-11): rent, electricity, water, internet. It falls on a day of the month
 * (1–28, or the last day) every 1, 2, 3, 6 or 12 months from its start, and its dues (RecurringExpenseDue) are opened
 * by the daily job when their reminder window starts. Nothing is ever paid by itself.
 */
class RecurringExpense extends Model implements BranchOwned
{
    use Auditable, BelongsToTenant, OwnedByBranch;

    /** day_of_month for «آخر يوم» in the month. */
    public const LAST_DAY = 0;

    public const INTERVALS = [1, 2, 3, 6, 12];

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'expected_amount' => 'decimal:3', 'amount_varies' => 'boolean', 'is_active' => 'boolean',
            'day_of_month' => 'integer', 'interval_months' => 'integer', 'remind_days_before' => 'integer',
            'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'dues_from' => 'immutable_date',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function dues(): HasMany
    {
        return $this->hasMany(RecurringExpenseDue::class);
    }

    /**
     * Its due dates from $from to $to (both included): the first on or after its start, then every interval_months
     * months, none after it ends.
     *
     * @return list<CarbonImmutable>
     */
    public function dueDatesBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = $this->starts_on->startOfDay();
        $from = $from->startOfDay();
        $end = $this->ends_on && $this->ends_on->lt($to) ? $this->ends_on : $to->startOfDay();
        $interval = max(1, (int) $this->interval_months);

        // Months counted from year 0, so stepping by the interval never overflows a short month.
        $month = $start->year * 12 + $start->month - 1;
        if ($this->dateIn($month)->lt($start)) {
            $month++;
        }
        $fromMonth = $from->year * 12 + $from->month - 1;
        if ($fromMonth > $month) {
            $month += intdiv($fromMonth - $month, $interval) * $interval;
        }

        $dates = [];
        for (; ($date = $this->dateIn($month))->lte($end); $month += $interval) {
            if ($date->gte($from)) {
                $dates[] = $date;
            }
        }

        return $dates;
    }

    /** Its date in a month counted from year 0: its day, or the month's last day. */
    private function dateIn(int $month): CarbonImmutable
    {
        $first = CarbonImmutable::create(intdiv($month, 12), $month % 12 + 1, 1);

        return (int) $this->day_of_month === self::LAST_DAY ? $first->endOfMonth()->startOfDay() : $first->setDay((int) $this->day_of_month);
    }
}
