<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\ShiftPresenter;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftRequest;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Gym\Services\Shifts\RosterService;
use App\Modules\Gym\Services\Shifts\ShiftRequestService;
use App\Modules\Gym\Services\Shifts\ShiftStatus;
use App\Modules\Gym\Services\Shifts\ShiftSummary;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** «دوامي» (2026-12-09): an employee's own shifts and requests — any account linked to an employee file, no permission. */
class MyShiftsController extends Controller
{
    /**
     * Her day, this week and the next (every shift of each day with who is on it — names only: never a colleague's
     * status, lateness or note), her requests and those waiting for her answer, and her month so far.
     */
    public function index(Request $request, ShiftStatus $statuses, ShiftSummary $summary): Response
    {
        $me = $this->me($request);
        $today = RosterService::today();
        $from = $today->subDays(($today->dayOfWeek + 1) % 7); // this week's Saturday
        $to = $from->addDays(13);
        $soon = $today->addDays(30);

        $mine = ShiftDay::with('shift:id,name')->where('employee_id', $me->id)->whereDate('date', $today->toDateString())->where('status', '!=', ShiftDay::CANCELLED)->orderBy('starts_at')->get();
        $status = $statuses->for($mine);
        $week = ShiftDay::with(['shift:id,name,color,starts_at,ends_at', 'employee:id,name'])->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where('status', ShiftDay::WORK)->orderBy('starts_at')->get();
        $colleagues = Employee::whereKeyNot($me->id)->whereNotNull('user_id')->where('status', '!=', 'terminated')->orderBy('name')->get(['id', 'name']);
        $requestRows = fn ($q) => $q->with(['employee:id,name', 'colleague:id,name', 'day.shift:id,name', 'colleagueDay.shift:id,name', 'decider:id,name'])->get()
            ->map(fn (ShiftRequest $r) => ShiftPresenter::request($r))->values();
        $cell = fn (ShiftDay $d) => ['day_id' => $d->id, 'date' => $d->date->toDateString(), 'shift' => $d->shift?->name, 'starts_at' => Shift::hm($d->starts_at), 'ends_at' => Shift::hm($d->ends_at)];

        return Inertia::render('Gym/Shifts/Mine', [
            'employee' => ['id' => $me->id, 'name' => $me->name],
            'today_date' => $today->toDateString(),
            'today' => $mine->map(fn (ShiftDay $d) => ['shift' => $d->shift?->name, 'status' => $d->status] + ShiftPresenter::person($d, $status[$d->id]))->values(),
            'roster' => $week->groupBy(fn (ShiftDay $d) => $d->date->toDateString())->map(fn ($rows) => $rows->groupBy('shift_id')->map(fn ($people) => [
                'name' => $people->first()->shift?->name, 'color' => $people->first()->shift?->color,
                // The shift's own times: a colleague's day changed for her alone is hers, not shown here.
                'starts_at' => Shift::hm($people->first()->shift?->starts_at), 'ends_at' => Shift::hm($people->first()->shift?->ends_at),
                'people' => $people->pluck('employee.name')->values()->all(), 'mine' => $people->contains('employee_id', $me->id),
            ])->values()),
            'from' => $from->toDateString(),
            'my_days' => ShiftDay::with('shift:id,name')->where('employee_id', $me->id)->where('status', ShiftDay::WORK)
                ->whereBetween('date', [$today->toDateString(), $soon->toDateString()])->orderBy('date')->orderBy('starts_at')->get()->map($cell)->values(),
            'colleague_days' => ShiftDay::with(['shift:id,name', 'employee:id,name'])->whereIn('employee_id', $colleagues->pluck('id'))->where('status', ShiftDay::WORK)
                ->whereBetween('date', [$today->toDateString(), $soon->toDateString()])->orderBy('date')->orderBy('starts_at')->get()
                ->map(fn (ShiftDay $d) => $cell($d) + ['employee_id' => $d->employee_id, 'employee' => $d->employee?->name])->values(),
            'colleagues' => $colleagues->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->name])->values(),
            'punches' => StaffAttendance::where('employee_id', $me->id)->where('clock_in_at', '>=', $today->subDays(ShiftRequestService::CORRECTION_DAYS)->startOfDay())
                ->latest('clock_in_at')->get()->map(fn (StaffAttendance $a) => [
                    'id' => $a->id, 'date' => $a->clock_in_at->setTimezone(Shift::zone())->toDateString(),
                    'in' => $a->clock_in_at->setTimezone(Shift::zone())->format('H:i'), 'out' => $a->clock_out_at?->setTimezone(Shift::zone())->format('H:i'),
                ])->values(),
            'requests' => $requestRows(ShiftRequest::where('employee_id', $me->id)->latest('id')->limit(20)),
            'to_answer' => $requestRows(ShiftRequest::where('colleague_id', $me->id)->where('status', ShiftRequest::AWAITING_COLLEAGUE)->oldest()),
            'month' => $summary->forEmployees(collect([$me->id]), $today->startOfMonth(), $today->endOfMonth())[$me->id],
            'correction_days' => ShiftRequestService::CORRECTION_DAYS,
        ]);
    }

    public function store(Request $request, ShiftRequestService $requests): RedirectResponse
    {
        $me = $this->me($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(ShiftRequest::TYPES))],
            'shift_day_id' => ['nullable', 'integer'],
            'colleague_day_id' => ['nullable', 'integer'],
            'colleague_id' => ['nullable', 'integer'],
            'change' => ['nullable', 'array'],
            // Each part named: validated() keeps only the parts with a rule.
            'change.kind' => ['nullable', 'string', 'max:20'],
            'change.staff_attendance_id' => ['nullable', 'integer'],
            'change.date' => ['nullable', 'date_format:Y-m-d'],
            'change.time' => ['nullable', 'date_format:H:i'],
            'change.in' => ['nullable', 'date_format:H:i'],
            'change.out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['reason' => 'السبب', 'change.date' => 'اليوم', 'change.time' => 'الساعة', 'change.in' => 'وقت الحضور', 'change.out' => 'وقت الانصراف']);
        $requests->create($me, $data, $request->user());

        return back()->with('success', 'أُرسل طلبك.');
    }

    /** The colleague's answer to a swap or a cover addressed to her (anyone else: 404). */
    public function answer(Request $request, int $shiftRequest, ShiftRequestService $requests): RedirectResponse
    {
        $me = $this->me($request);
        $found = ShiftRequest::where('colleague_id', $me->id)->findOrFail($shiftRequest);
        $accept = $request->validate(['accept' => ['required', 'boolean']])['accept'];
        $requests->answer($found, $me, (bool) $accept);

        return back()->with('success', $accept ? 'وافقتِ على الطلب؛ ينتظر اعتماد الإدارة.' : 'اعتذرتِ عن الطلب.');
    }

    /** Her own request, before a decision (anyone else's: 404). */
    public function withdraw(Request $request, int $shiftRequest, ShiftRequestService $requests): RedirectResponse
    {
        $me = $this->me($request);
        $requests->withdraw(ShiftRequest::where('employee_id', $me->id)->findOrFail($shiftRequest), $me);

        return back()->with('success', 'سُحب الطلب.');
    }

    /** The signed-in account's own employee file; none: 404 (the page and its requests are hers alone). */
    protected function me(Request $request): Employee
    {
        return Employee::where('user_id', $request->user()->id)->firstOrFail();
    }
}
