<?php

namespace App\Modules\Gym\Services\Shifts;

use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\StaffAttendance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Each employee's month against her shifts (2026-12-09), up to now: days planned, present, absent and on leave; times
 * late and left early with their minutes; hours planned and worked; and the hours punched outside any shift of hers
 * («خارج الدوام»: a number only — never overtime, never money). Read from the punches as ShiftStatus reads each day.
 */
final class ShiftSummary
{
    public function __construct(private readonly ShiftStatus $statuses) {}

    /**
     * @param  Collection<int, int>  $employeeIds
     * @return array<int, array{planned_days: int, present_days: int, absent_days: int, leave_days: int, late_count: int, late_minutes: int, early_count: int, early_minutes: int, planned_hours: float, worked_hours: float, outside_hours: float}>
     */
    public function forEmployees(Collection $employeeIds, CarbonImmutable $from, CarbonImmutable $to, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = RosterService::today()->toDateString();
        $last = min($to->toDateString(), $today);

        $days = ShiftDay::whereIn('employee_id', $employeeIds)->whereBetween('date', [$from->toDateString(), $last])
            ->where('status', '!=', ShiftDay::CANCELLED)->get();
        $status = $this->statuses->for($days, $now);
        $punches = StaffAttendance::whereIn('employee_id', $employeeIds)->whereNotNull('clock_out_at')
            ->where('clock_in_at', '>=', $from->startOfDay())->where('clock_in_at', '<=', CarbonImmutable::parse($last)->endOfDay())
            ->get(['employee_id', 'clock_in_at', 'clock_out_at'])->groupBy('employee_id');

        $out = [];
        foreach ($employeeIds as $employeeId) {
            $hers = $days->where('employee_id', $employeeId);
            $read = $hers->mapWithKeys(fn (ShiftDay $d) => [$d->id => $status[$d->id]]);
            $planned = $hers->filter(fn (ShiftDay $d) => ! in_array($read[$d->id]['state'], ['cancelled', 'leave'], true));
            $dates = fn (Collection $rows) => $rows->map(fn (ShiftDay $d) => $d->date->toDateString())->unique()->count();
            $inState = fn (array $states) => $planned->filter(fn (ShiftDay $d) => in_array($read[$d->id]['state'], $states, true));

            // Working hours punched, and how much of them fell inside one of her planned shifts.
            $windows = $this->merge($planned->map(fn (ShiftDay $d) => [$d->plannedStart()->getTimestamp(), $d->plannedEnd()->getTimestamp()])->values()->all());
            $worked = 0;
            $inside = 0;
            foreach ($punches->get($employeeId, collect()) as $p) {
                [$a, $b] = [$p->clock_in_at->getTimestamp(), $p->clock_out_at->getTimestamp()];
                $worked += max(0, $b - $a);
                foreach ($windows as [$s, $e]) {
                    $inside += max(0, min($b, $e) - max($a, $s));
                }
            }

            $out[$employeeId] = [
                'planned_days' => $dates($planned),
                'present_days' => $dates($inState(['on_shift', 'done', 'no_checkout'])),
                'absent_days' => $dates($inState(['absent'])),
                'leave_days' => $dates($hers->filter(fn (ShiftDay $d) => $read[$d->id]['state'] === 'leave')),
                'late_count' => $planned->filter(fn (ShiftDay $d) => $read[$d->id]['late'] > 0)->count(),
                'late_minutes' => (int) $planned->sum(fn (ShiftDay $d) => $read[$d->id]['late']),
                'early_count' => $planned->filter(fn (ShiftDay $d) => $read[$d->id]['early'] > 0)->count(),
                'early_minutes' => (int) $planned->sum(fn (ShiftDay $d) => $read[$d->id]['early']),
                'planned_hours' => round($planned->sum(fn (ShiftDay $d) => $d->plannedEnd()->getTimestamp() - $d->plannedStart()->getTimestamp()) / 3600, 2),
                'worked_hours' => round($worked / 3600, 2),
                'outside_hours' => round(max(0, $worked - $inside) / 3600, 2),
            ];
        }

        return $out;
    }

    /** @param list<array{0: int, 1: int}> $intervals @return list<array{0: int, 1: int}> */
    private function merge(array $intervals): array
    {
        usort($intervals, fn ($x, $y) => $x[0] <=> $y[0]);
        $merged = [];
        foreach ($intervals as [$s, $e]) {
            if ($merged && $s <= $merged[count($merged) - 1][1]) {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $e);
            } else {
                $merged[] = [$s, $e];
            }
        }

        return $merged;
    }
}
