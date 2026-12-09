<?php

namespace App\Modules\Gym\Services\Shifts;

use App\Core\Audit\AuditLogger;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftPattern;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The days of the roster (2026-12-09), generated from the weekly roster that repeats: one row per date, shift and
 * employee, with the shift's times copied in. Generation only fills what is missing (run nightly and after every
 * change, it creates nothing twice). A change to the roster or a shift's times reaches the generated (pattern) rows
 * from tomorrow on: today and the past never change here, and rows management set by hand, a swap or an approved
 * request are never touched. A row displaced by a swap stays, cancelled, so the roster cannot bring that employee back.
 */
final class RosterService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(Shift::zone())->startOfDay();
    }

    /** How far ahead days exist: the end of next month, so the month view shows real days. */
    public function horizonEnd(CarbonImmutable $today): CarbonImmutable
    {
        return $today->addMonthNoOverflow()->endOfMonth()->startOfDay();
    }

    /** Create the rows the roster wants and that do not exist yet; returns how many were created. */
    public function generate(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $rows = [];
        foreach ($this->wanted($from->startOfDay(), $to->startOfDay()) as $row) {
            $rows[] = $row + ['tenant_id' => $this->tenantId(), 'source' => ShiftDay::PATTERN, 'created_at' => now(), 'updated_at' => now()];
        }

        $created = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $created += ShiftDay::query()->insertOrIgnore($chunk);
        }

        return $created;
    }

    /**
     * Bring the generated rows from max($from, tomorrow) to the horizon in step with the roster and the shifts: a row
     * still wanted keeps its id (a pending request keeps its day) with the shift's current times and the employee's
     * status; one no longer wanted goes; a missing one is created.
     */
    public function regenerate(CarbonImmutable $from): int
    {
        $start = max($from->startOfDay(), self::today()->addDay());
        $end = $this->horizonEnd(self::today());
        if ($start->greaterThan($end)) {
            return 0;
        }

        return DB::transaction(function () use ($start, $end) {
            $wanted = collect($this->wanted($start, $end))->keyBy(fn ($r) => $r['date'].'|'.$r['shift_id'].'|'.$r['employee_id']);
            $changed = 0;

            ShiftDay::where('source', ShiftDay::PATTERN)->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->lockForUpdate()->get()
                ->each(function (ShiftDay $day) use ($wanted, &$changed) {
                    $key = $day->date->toDateString().'|'.$day->shift_id.'|'.$day->employee_id;
                    $want = $wanted->pull($key);
                    if (! $want) {
                        $day->delete();
                        $changed++;

                        return;
                    }
                    $day->fill(['starts_at' => $want['starts_at'], 'ends_at' => $want['ends_at'], 'status' => $want['status'], 'branch_id' => $want['branch_id']]);
                    if ($day->isDirty()) {
                        $day->save();
                        $changed++;
                    }
                });

            $rows = $wanted->values()->map(fn ($r) => $r + ['tenant_id' => $this->tenantId(), 'source' => ShiftDay::PATTERN, 'created_at' => now(), 'updated_at' => now()])->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                $changed += ShiftDay::query()->insertOrIgnore($chunk);
            }

            return $changed;
        });
    }

    /**
     * Who is on this shift on this weekday from $from: the lines in force then close the day before (or go, if they
     * had not started yet), new ones open, and the generated days follow from tomorrow on.
     *
     * @param  list<int>  $employeeIds
     */
    public function setPattern(Shift $shift, int $weekday, array $employeeIds, CarbonImmutable $from, User $by): void
    {
        $from = $from->startOfDay();

        DB::transaction(function () use ($shift, $weekday, $employeeIds, $from, $by) {
            Shift::whereKey($shift->id)->lockForUpdate()->first();
            $lines = ShiftPattern::with('employee:id,name')->where('shift_id', $shift->id)->where('weekday', $weekday)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))->get();
            $before = $lines->filter(fn (ShiftPattern $l) => $l->effective_from->lessThanOrEqualTo($from))->pluck('employee.name')->sort()->values()->all();

            foreach ($lines as $line) {
                $line->effective_from->greaterThanOrEqualTo($from)
                    ? $line->delete()
                    : $line->update(['effective_to' => $from->subDay()->toDateString()]);
            }
            foreach (array_values(array_unique($employeeIds)) as $employeeId) {
                ShiftPattern::create(['shift_id' => $shift->id, 'employee_id' => $employeeId, 'weekday' => $weekday, 'effective_from' => $from->toDateString(), 'created_by' => $by->id]);
            }

            $after = Employee::whereIn('id', $employeeIds)->orderBy('name')->pluck('name')->all();
            $this->audit->log('shifts.pattern_changed', $shift, ['shift' => $shift->name, 'weekday' => $weekday, 'from' => $from->toDateString(), 'before' => $before, 'after' => $after]);

            $this->regenerate($from);
        });
    }

    /**
     * The employee file's status reaches her days from tomorrow on: on leave, her generated days become leave; back at
     * work, they are work again; her service ended, every day of hers is cancelled (her shift shows uncovered).
     */
    public function syncEmployeeStatus(Employee $employee): void
    {
        $tomorrow = self::today()->addDay()->toDateString();
        $future = fn () => ShiftDay::where('employee_id', $employee->id)->whereDate('date', '>=', $tomorrow);

        match ($employee->status) {
            'on_leave' => $future()->where('source', ShiftDay::PATTERN)->where('status', ShiftDay::WORK)->update(['status' => ShiftDay::LEAVE, 'updated_at' => now()]),
            'terminated' => $this->endService($employee, $future()),
            default => $this->backAtWork($future),
        };

        if ($employee->status !== 'terminated') {
            $this->generate(self::today()->addDay(), $this->horizonEnd(self::today()));
        }
    }

    /** Back at work: leave days are work again, and days cancelled when her service ended come back (re-hired). */
    private function backAtWork(callable $future): int
    {
        $future()->where('source', ShiftDay::PATTERN)->where('status', ShiftDay::LEAVE)->update(['status' => ShiftDay::WORK, 'updated_at' => now()]);
        // Generated ones go, so the roster makes them again as it stands now; the others are her own days again.
        $future()->where('status', ShiftDay::CANCELLED)->where('note', 'انتهت الخدمة')->where('source', ShiftDay::PATTERN)->delete();

        return $future()->where('status', ShiftDay::CANCELLED)->where('note', 'انتهت الخدمة')->update(['status' => ShiftDay::WORK, 'note' => null, 'updated_at' => now()]);
    }

    /** The future rows of this shift on this weekday that the roster does not own (set by hand, a swap, a request). */
    public function manualRowsAffected(Shift $shift, int $weekday, CarbonImmutable $from): int
    {
        $start = max($from->startOfDay(), self::today()->addDay());

        return ShiftDay::where('shift_id', $shift->id)->where('source', '!=', ShiftDay::PATTERN)
            ->whereDate('date', '>=', $start->toDateString())
            ->whereRaw('EXTRACT(DOW FROM date) = ?', [$weekday])
            ->count();
    }

    private function endService(Employee $employee, $query): int
    {
        $count = $query->where('status', '!=', ShiftDay::CANCELLED)->update(['status' => ShiftDay::CANCELLED, 'note' => 'انتهت الخدمة', 'updated_at' => now()]);
        if ($count) {
            $this->audit->log('shifts.day_changed', $employee, ['employee' => $employee->name, 'reason' => 'انتهت الخدمة', 'days' => $count]);
        }

        return $count;
    }

    /**
     * The rows the roster wants between two dates: each active work shift's lines in force on each date, for employees
     * still in service; leave for one on leave. A closed shift or day keeps its rows as they are: the closure itself
     * is what reads them cancelled (ShiftStatus), so reopening it is just removing it.
     *
     * @return list<array{date: string, shift_id: int, employee_id: int, branch_id: ?int, starts_at: string, ends_at: string, status: string}>
     */
    private function wanted(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($from->greaterThan($to)) {
            return [];
        }

        $shifts = Shift::active()->where('kind', Shift::WORK)->get()->keyBy('id');
        $lines = ShiftPattern::whereIn('shift_id', $shifts->keys())
            ->whereDate('effective_from', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
            ->get();
        $statuses = Employee::whereIn('id', $lines->pluck('employee_id')->unique())->pluck('status', 'id');

        $rows = [];
        for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
            $day = $date->toDateString();
            foreach ($lines as $line) {
                if ($line->weekday !== $date->dayOfWeek || $line->effective_from->greaterThan($date) || ($line->effective_to && $line->effective_to->lessThan($date))) {
                    continue;
                }
                $status = $statuses[$line->employee_id] ?? null;
                if ($status === null || $status === 'terminated') {
                    continue;
                }
                $shift = $shifts[$line->shift_id];
                $rows[] = [
                    'date' => $day, 'shift_id' => $shift->id, 'employee_id' => $line->employee_id, 'branch_id' => $shift->branch_id,
                    'starts_at' => $shift->starts_at, 'ends_at' => $shift->ends_at,
                    'status' => $status === 'on_leave' ? ShiftDay::LEAVE : ShiftDay::WORK,
                ];
            }
        }

        return $rows;
    }

    private function tenantId(): int
    {
        return (int) app(TenantContext::class)->require()->id;
    }
}
