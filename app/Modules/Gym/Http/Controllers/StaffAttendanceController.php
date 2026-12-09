<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\ClubTime;
use App\Core\Support\Period;
use App\Core\Tenancy\BranchContext;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Access\AccessControlService;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Gym\Services\Shifts\AttendanceCorrections;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Unified staff attendance log: fingerprint devices and manual punches. */
class StaffAttendanceController extends Controller
{
    public function index(Request $request): Response
    {
        $period = Period::fromRequest($request, 'month');

        $rows = BranchContext::scope(StaffAttendance::with(['employee:id,name', 'user:id,name', 'user.employee:id,user_id,name', 'device:id,name']))
            ->tap(fn ($q) => $period->apply($q, 'clock_in_at'))
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->latest('clock_in_at')->paginate(50)->withQueryString()
            ->through(fn (StaffAttendance $a) => [
                'id' => $a->id, 'user' => $a->personName(), 'method' => $a->method, 'device' => $a->device?->name,
                'date' => $a->clock_in_at->toDateString(), 'in' => $a->clock_in_at->format('H:i'), 'out' => $a->clock_out_at?->format('H:i'),
                'hours' => $a->clock_out_at ? round($a->clock_in_at->diffInMinutes($a->clock_out_at) / 60, 2) : null,
            ]);

        // Over the whole period (not just this page): hours worked and punches left open. Each person's days and hours
        // are the staff attendance report (the reports page).
        $punches = BranchContext::scope(StaffAttendance::query())
            ->tap(fn ($q) => $period->apply($q, 'clock_in_at'))
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->get(['clock_in_at', 'clock_out_at']);

        return Inertia::render('Gym/StaffAttendance/Index', [
            'rows' => $rows,
            'stats' => [
                'hours' => round($punches->sum(fn ($a) => $a->clock_out_at ? $a->clock_in_at->diffInMinutes($a->clock_out_at) : 0) / 60, 2),
                'open' => $punches->whereNull('clock_out_at')->count(),
            ],
            // Every employee file (2026-12-08): attendance is the file's, with or without a sign-in account.
            'staff' => Employee::orderBy('name')->get(['id', 'name'])->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->name])->values(),
            'period' => $period->toArray(),
            'filters' => ['employee_id' => $request->integer('employee_id') ?: null],
            'can' => ['manage' => $request->user()->can('staff_attendance.manage'), 'shifts' => $request->user()->can('staff_shifts.view')],
        ]);
    }

    /** A recorded punch given other times, with a reason (2026-12-09): the old times stay in the audit trail. */
    public function update(Request $request, StaffAttendance $attendance, AttendanceCorrections $corrections): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'in' => ['required', 'date_format:H:i'],
            'out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['date' => 'التاريخ', 'in' => 'وقت الحضور', 'out' => 'وقت الانصراف', 'reason' => 'سبب التعديل']);

        $in = CarbonImmutable::parse($data['date'].' '.$data['in']);
        $out = isset($data['out']) ? CarbonImmutable::parse($data['date'].' '.$data['out']) : null;
        $corrections->edit($attendance, $in, $out, $data['reason']);

        return back()->with('success', 'عُدّلت البصمة.');
    }

    /**
     * Any staff member can punch herself in/out from the panel. A second press within the punch window is the same
     * punch (staffPunch gives the record back untouched): she is told which one was recorded and when, not «recorded»
     * again as if it counted twice.
     */
    public function punch(Request $request, AccessControlService $access): RedirectResponse
    {
        $record = $access->staffPunch($request->user(), null, 'manual');

        if (! $record->wasRecentlyCreated && ! $record->wasChanged('clock_out_at')) {
            return back()->with('success', $record->clock_out_at
                ? 'سُجّل انصرافكِ قبل لحظات ('.ClubTime::clock($record->clock_out_at).')، فلم تُحسب بصمة ثانية.'
                : 'سُجّل حضوركِ قبل لحظات ('.ClubTime::clock($record->clock_in_at).')، فلم تُحسب بصمة ثانية.');
        }

        return back()->with('success', $record->clock_out_at ? 'تم تسجيل الانصراف.' : 'تم تسجيل الحضور.');
    }
}
