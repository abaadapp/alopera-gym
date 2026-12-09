<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftClosure;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Services\Shifts\RosterEditor;
use App\Modules\Gym\Services\Shifts\RosterService;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Management's changes to the roster (2026-12-09, staff_shifts.manage): the weekly roster, a day, a swap, a closed day. */
class RosterController extends Controller
{
    public function __construct(private readonly RosterEditor $editor, private readonly RosterService $roster) {}

    /** Who is on a shift on a weekday, from a date after today (today changes through its own cell). */
    public function pattern(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'shift_id' => ['required', 'integer', TenantRule::exists('gym_shifts')->whereNull('archived_at')->where('kind', Shift::WORK)],
            'weekday' => ['required', 'integer', 'between:0,6'],
            'employee_ids' => ['present', 'array'],
            'employee_ids.*' => ['integer', $this->inService()],
            'from' => ['required', 'date', 'after:today'],
        ], ['from.after' => 'يسري الجدول الثابت من الغد أو بعده؛ لتغيير اليوم غيّري خانته.'], ['from' => 'يسري من', 'employee_ids.*' => 'الموظفة']);

        $shift = Shift::findOrFail($data['shift_id']);
        $from = CarbonImmutable::parse($data['from']);
        $manual = $this->roster->manualRowsAffected($shift, (int) $data['weekday'], $from);
        $this->roster->setPattern($shift, (int) $data['weekday'], array_map('intval', $data['employee_ids']), $from, $request->user());

        return back()->with('success', 'حُفظ الجدول الثابت من '.$from->toDateString().'.')
            ->with('warning', $manual ? "{$manual} من الأيام القادمة عليها تغيير يدوي أو تبديل ولم تتغير." : null);
    }

    public function assign(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'shift_id' => ['required', 'integer', TenantRule::exists('gym_shifts')->whereNull('archived_at')->where('kind', Shift::WORK)],
            'date' => ['required', 'date'],
            'employee_id' => ['required', 'integer', $this->inService()],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [], ['employee_id' => 'الموظفة', 'reason' => 'السبب']);

        $result = $this->editor->assign(Shift::findOrFail($data['shift_id']), CarbonImmutable::parse($data['date']), (int) $data['employee_id'], $data['reason'] ?? null, $request->user());

        return back()->with('success', 'أُضيفت الموظفة إلى الفترة.')->with('warning', $result['warnings'] ? implode(' · ', $result['warnings']) : null);
    }

    public function update(Request $request, ShiftDay $day): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in([ShiftDay::WORK, ShiftDay::LEAVE, ShiftDay::CANCELLED])],
            'starts_at' => ['sometimes', 'date_format:H:i'],
            'ends_at' => ['sometimes', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [], ['starts_at' => 'البداية', 'ends_at' => 'النهاية', 'reason' => 'السبب']);
        $reason = $data['reason'] ?? null;
        unset($data['reason']);

        $this->editor->update($day, $data, $reason, $request->user());

        return back()->with('success', 'حُفظ تغيير اليوم.')->with('warning', ($w = $this->editor->overlaps($day->fresh())) ? implode(' · ', $w) : null);
    }

    public function remove(Request $request, ShiftDay $day): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $this->editor->remove($day, $data['reason'] ?? null, $request->user());

        return back()->with('success', 'أُزيلت الموظفة من الفترة في هذا اليوم.');
    }

    public function swap(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'a' => ['required', 'integer', TenantRule::exists('gym_shift_days')],
            'b' => ['required', 'integer', TenantRule::exists('gym_shift_days'), 'different:a'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], ['b.different' => 'اختاري خانتين مختلفتين.']);

        $this->editor->swap(ShiftDay::findOrFail($data['a']), ShiftDay::findOrFail($data['b']), $data['reason'] ?? null, $request->user());

        return back()->with('success', 'تم التبديل.');
    }

    public function close(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'shift_id' => ['nullable', 'integer', TenantRule::exists('gym_shifts')],
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['reason' => 'السبب']);

        $shift = isset($data['shift_id']) ? Shift::findOrFail($data['shift_id']) : null;
        $this->editor->close(CarbonImmutable::parse($data['date']), $shift, $data['reason'], $request->user());

        return back()->with('success', $shift ? 'أُلغيت الفترة في هذا اليوم.' : 'سُجّل النادي مغلقًا في هذا اليوم.');
    }

    public function reopen(Request $request, ShiftClosure $closure): RedirectResponse
    {
        $this->editor->reopen($closure, $request->user());

        return back()->with('success', 'عاد اليوم كما في الجدول.');
    }

    /** An employee file of this club still in service (active or on leave). */
    private function inService()
    {
        return TenantRule::exists('gym_employees')->whereIn('status', array_keys(array_diff_key(Employee::STATUSES, ['terminated' => true])));
    }
}
