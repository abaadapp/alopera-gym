<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\ShiftPresenter;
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
    /** Open requests first (waiting for management, then for a colleague), then the last decided. Without staff_shifts.view: corrections only. */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $base = fn () => ShiftRequest::with(['employee:id,name', 'colleague:id,name', 'day.shift:id,name', 'colleagueDay.shift:id,name', 'decider:id,name'])
            ->when(! $user->can('staff_shifts.view'), fn ($q) => $q->where('type', ShiftRequest::CORRECTION));
        $rows = fn ($q) => $q->get()->map(fn (ShiftRequest $r) => ShiftPresenter::request($r, $user))->values();

        return Inertia::render('Gym/Shifts/Requests', [
            'pending' => $rows($base()->where('status', ShiftRequest::PENDING)->oldest()),
            'awaiting' => $rows($base()->where('status', ShiftRequest::AWAITING_COLLEAGUE)->oldest()),
            'done' => $rows($base()->whereNotIn('status', [ShiftRequest::PENDING, ShiftRequest::AWAITING_COLLEAGUE])->latest('updated_at')->limit(50)),
        ]);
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
