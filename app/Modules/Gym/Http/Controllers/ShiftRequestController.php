<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\ShiftRequest;
use App\Modules\Gym\Services\Shifts\ShiftRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Management's side of the staff requests (2026-12-09): the list, approval and rejection. Opened with staff_shifts.view;
 * a punch correction is decided with staff_attendance.manage, every other request with staff_shifts.manage.
 */
class ShiftRequestController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Gym/Shifts/Requests', []);
    }

    public function approve(Request $request, ShiftRequest $shiftRequest, ShiftRequestService $requests): RedirectResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;
        $requests->approve($shiftRequest, $request->user(), $note);

        return back()->with('success', 'اعتُمد الطلب.');
    }

    public function reject(Request $request, ShiftRequest $shiftRequest, ShiftRequestService $requests): RedirectResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;
        $requests->reject($shiftRequest, $request->user(), $note);

        return back()->with('success', 'رُفض الطلب.');
    }
}
