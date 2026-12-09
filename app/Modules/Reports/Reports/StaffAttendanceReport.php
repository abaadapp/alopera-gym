<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\ReportSheet as S;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * حضور الموظفين: days present and hours worked for each member of staff, from fingerprint devices and punches in
 * the panel, and who left without punching out. Punching stays in its section.
 */
final class StaffAttendanceReport extends Report
{
    public const METHODS = ['manual' => 'يدوي من اللوحة', 'fingerprint' => 'بصمة', 'face' => 'الوجه', 'palm' => 'كف اليد', 'device' => 'جهاز البوابة', 'card' => 'بطاقة', 'pin' => 'رمز PIN', 'correction' => 'تصحيح'];

    private const FIGURES = [
        'staff' => ['موظفون حضروا', S::INT], 'days' => ['أيام حضور', S::INT], 'hours' => ['ساعات العمل', S::NUMBER], 'open' => ['بلا انصراف', S::INT],
    ];

    public function page(ReportFilters $f, User $user): array
    {
        $summary = $this->summary($this->base($f)->with(['employee:id,name', 'user:id,name', 'user.employee:id,user_id,name'])->get());
        $comparison = $this->compare($this->totals($summary), $this->totals($this->summary($this->base($f, $f->prevFrom, $f->prevTo)->with(['employee:id,name', 'user:id,name', 'user.employee:id,user_id,name'])->get())));

        return [
            'comparison' => $comparison,
            'summary' => $summary,
            'records' => $this->base($f)->with(['employee:id,name', 'user:id,name', 'user.employee:id,user_id,name', 'device:id,name'])->latest('clock_in_at')->paginate(50)->withQueryString()
                ->through(fn (StaffAttendance $a) => [
                    'id' => $a->id, 'user' => $a->personName(), 'method' => self::METHODS[$a->method] ?? $a->method, 'device' => $a->device?->name,
                    'date' => $a->clock_in_at->toDateString(), 'in' => $a->clock_in_at->format('H:i'), 'out' => $a->clock_out_at?->format('H:i'), 'hours' => $this->hours($a),
                ]),
            // Every employee file (2026-12-08): attendance is the file's, with or without a sign-in account.
            'staff' => Employee::orderBy('name')->get(['id', 'name'])->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->name])->values(),
            'options' => ['employee_id' => $f->integer('employee_id')],
            'empty' => $summary->isEmpty(),
        ];
    }

    public function export(ReportFilters $f, User $user): array
    {
        $summary = $this->summary($this->base($f)->with(['employee:id,name', 'user:id,name', 'user.employee:id,user_id,name'])->get());
        $comparison = $this->compare($this->totals($summary), $this->totals($this->summary($this->base($f, $f->prevFrom, $f->prevTo)->with(['employee:id,name', 'user:id,name', 'user.employee:id,user_id,name'])->get())));
        $person = $f->integer('employee_id') ? Employee::find($f->integer('employee_id'))?->name : null;

        return [
            'empty' => $summary->isEmpty(),
            'filters' => [['الموظف', $person ?? 'الكل']],
            'sheets' => [
                S::summary($comparison, self::FIGURES),
                new S('ملخص الموظفين', [['الموظف', S::TEXT], ['أيام الحضور', S::INT], ['ساعات العمل', S::NUMBER], ['السجلات', S::INT], ['بلا انصراف', S::INT]],
                    $summary->map(fn ($s) => [$s['user'], $s['days'], $s['hours'], $s['records'], $s['open']])->all()),
                new S('السجلات', [['الموظف', S::TEXT], ['التاريخ', S::TEXT], ['الحضور', S::TEXT], ['الانصراف', S::TEXT], ['الساعات', S::NUMBER], ['الطريقة', S::TEXT], ['الجهاز', S::TEXT]],
                    (function () use ($f) {
                        foreach ($this->base($f)->with(['employee:id,name', 'user:id,name', 'user.employee:id,user_id,name', 'device:id,name'])->orderBy('clock_in_at')->orderBy('id')->lazy(500) as $a) {
                            yield [$a->personName(), $a->clock_in_at->toDateString(), $a->clock_in_at->format('H:i'), $a->clock_out_at?->format('H:i') ?? 'لم ينصرف', $this->hours($a), self::METHODS[$a->method] ?? $a->method, $a->device?->name];
                        }
                    })()),
            ],
        ];
    }

    private function base(ReportFilters $f, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Builder
    {
        return $this->in(StaffAttendance::query(), $f)
            ->whereBetween('clock_in_at', [($from ?? $f->from)->startOfDay(), ($to ?? $f->to)->endOfDay()])
            ->when($f->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id));
    }

    private function hours(StaffAttendance $a): ?float
    {
        return $a->clock_out_at ? round($a->clock_in_at->diffInMinutes($a->clock_out_at) / 60, 2) : null;
    }

    /** Per person over the whole period: days present, hours worked, punches left open. */
    private function summary(Collection $records): Collection
    {
        // Per employee file; an account with no file (the owner, say) is a person of its own.
        return $records->groupBy(fn (StaffAttendance $a) => $a->employee_id ? 'e'.$a->employee_id : 'u'.$a->user_id)->map(fn ($rows) => [
            'user' => $rows->first()->personName(),
            'days' => $rows->map(fn ($a) => $a->clock_in_at->toDateString())->unique()->count(),
            'hours' => round($rows->sum(fn ($a) => $a->clock_out_at ? $a->clock_in_at->diffInMinutes($a->clock_out_at) : 0) / 60, 2),
            'open' => $rows->whereNull('clock_out_at')->count(),
            'records' => $rows->count(),
        ])->sortByDesc('hours')->values();
    }

    private function totals(Collection $summary): array
    {
        return ['staff' => $summary->count(), 'days' => $summary->sum('days'), 'hours' => round($summary->sum('hours'), 2), 'open' => $summary->sum('open')];
    }
}
