<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\ShiftRequest;
use App\Modules\Gym\Services\Shifts\ShiftRequestService;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** «دوامي» (2026-12-09): an employee's own shifts and requests — any account linked to an employee file, no permission. */
class MyShiftsController extends Controller
{
    public function index(Request $request): Response
    {
        $employee = $this->me($request);

        return Inertia::render('Gym/Shifts/Mine', ['employee' => ['id' => $employee->id, 'name' => $employee->name]]);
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
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['reason' => 'السبب']);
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
