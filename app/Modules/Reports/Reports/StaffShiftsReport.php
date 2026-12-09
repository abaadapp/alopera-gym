<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Services\Shifts\ShiftStatus;
use App\Modules\Gym\Services\Shifts\ShiftSummary;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\ReportSheet as S;
use Illuminate\Support\Collection;

/**
 * الالتزام بالدوام (2026-12-09): for each employee with shifts in the period (up to today), the days planned, present,
 * absent and on leave, the times late and left early with their minutes, hours planned and worked, and the hours
 * punched outside her shifts; with one employee chosen, her days one by one. Numbers only: nothing reaches the payroll.
 */
final class StaffShiftsReport extends Report
{
    public const STATES = [
        'upcoming' => 'لم يبدأ', 'not_in_yet' => 'لم تحضر بعد', 'on_shift' => 'في الدوام', 'done' => 'حضرت',
        'no_checkout' => 'لم تسجل انصرافًا', 'absent' => 'غائبة', 'leave' => 'إجازة', 'cancelled' => 'ملغى',
    ];

    public function page(ReportFilters $f, User $user): array
    {
        $summary = $this->summary($f);

        return [
            'summary' => $summary,
            'days' => $f->integer('employee_id') ? $this->days($f)->values() : [],
            'staff' => Employee::whereHas('shiftDays')->orderBy('name')->get(['id', 'name'])->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->name])->values(),
            'options' => ['employee_id' => $f->integer('employee_id')],
            'empty' => $summary->isEmpty(),
        ];
    }

    public function export(ReportFilters $f, User $user): array
    {
        $summary = $this->summary($f);
        $person = $f->integer('employee_id') ? Employee::find($f->integer('employee_id'))?->name : null;

        return [
            'empty' => $summary->isEmpty(),
            'filters' => [['الموظفة', $person ?? 'الكل']],
            'sheets' => [
                new S('ملخص الموظفات', [
                    ['الموظفة', S::TEXT], ['أيام الدوام', S::INT], ['أيام الحضور', S::INT], ['الغياب', S::INT], ['الإجازات', S::INT],
                    ['مرات التأخير', S::INT], ['دقائق التأخير', S::INT], ['مرات الخروج المبكر', S::INT], ['دقائق الخروج المبكر', S::INT],
                    ['الساعات المخططة', S::NUMBER], ['ساعات العمل', S::NUMBER], ['خارج الدوام (ساعة)', S::NUMBER],
                ], $summary->map(fn ($s) => [
                    $s['name'], $s['planned_days'], $s['present_days'], $s['absent_days'], $s['leave_days'], $s['late_count'], $s['late_minutes'],
                    $s['early_count'], $s['early_minutes'], $s['planned_hours'], $s['worked_hours'], $s['outside_hours'],
                ])->all()),
                new S('الأيام', [
                    ['الموظفة', S::TEXT], ['التاريخ', S::TEXT], ['الفترة', S::TEXT], ['المخطط', S::TEXT], ['الحضور', S::TEXT], ['الانصراف', S::TEXT],
                    ['الحالة', S::TEXT], ['التأخير (دقيقة)', S::INT], ['الخروج المبكر (دقيقة)', S::INT],
                ], $this->days($f)->map(fn ($d) => [
                    $d['employee'], $d['date'], $d['shift'], $d['planned'], $d['in'], $d['out'], self::STATES[$d['state']] ?? $d['state'], $d['late'], $d['early'],
                ])->all()),
            ],
        ];
    }

    /** @return Collection<int, array<string, mixed>> one row per employee with shifts in the period */
    private function summary(ReportFilters $f): Collection
    {
        $ids = $this->rows($f)->pluck('employee_id')->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $names = Employee::whereIn('id', $ids)->pluck('name', 'id');
        $figures = app(ShiftSummary::class)->forEmployees($ids, $f->from, $f->to);

        return $ids->map(fn ($id) => ['employee_id' => $id, 'name' => $names[$id] ?? '—'] + $figures[$id])
            ->sortBy('name')->values();
    }

    /** Each planned day of the period up to today, as it reads from the punches. */
    private function days(ReportFilters $f): Collection
    {
        $rows = $this->rows($f)->load(['employee:id,name', 'shift:id,name'])->sortBy(fn (ShiftDay $d) => $d->date->toDateString().' '.$d->starts_at.' '.$d->employee?->name)->values();
        $status = app(ShiftStatus::class)->for($rows);

        return $rows->map(fn (ShiftDay $d) => [
            'employee' => $d->employee?->name, 'date' => $d->date->toDateString(), 'shift' => $d->shift?->name,
            'planned' => Shift::hm($d->starts_at).'–'.Shift::hm($d->ends_at),
        ] + $status[$d->id]);
    }

    /** @return Collection<int, ShiftDay> */
    private function rows(ReportFilters $f): Collection
    {
        $last = min($f->to->toDateString(), now(Shift::zone())->toDateString());

        return $this->in(ShiftDay::query(), $f)->whereBetween('date', [$f->from->toDateString(), $last])
            ->where('status', '!=', ShiftDay::CANCELLED)
            ->when($f->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->get();
    }
}
