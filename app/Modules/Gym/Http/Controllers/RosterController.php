<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\ShiftPresenter;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftClosure;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftPattern;
use App\Modules\Gym\Models\ShiftRequest;
use App\Modules\Gym\Services\Shifts\RosterEditor;
use App\Modules\Gym\Services\Shifts\RosterService;
use App\Modules\Gym\Services\Shifts\ShiftStatus;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Management's changes to the roster (2026-12-09, staff_shifts.manage): the weekly roster, a day, a swap, a closed day. */
class RosterController extends Controller
{
    public function __construct(private readonly RosterEditor $editor, private readonly RosterService $roster) {}

    /** «اليوم»: each shift of a date in time order, its people and how each reads from the punches, the gaps. */
    public function today(Request $request, ShiftStatus $statuses): Response
    {
        $date = $this->dateFrom($request);
        $days = ShiftDay::with('employee:id,name')->whereDate('date', $date->toDateString())->where('status', '!=', ShiftDay::CANCELLED)->get();
        $status = $statuses->for($days);
        $coverage = $statuses->coverage($date, $days);
        $closures = ShiftClosure::whereDate('date', $date->toDateString())->get();
        $running = collect($coverage['required'])->merge($days->pluck('shift_id'))->merge($coverage['breaks'])->unique();

        $shifts = Shift::whereIn('id', $running)->orderBy('starts_at')->get()->map(fn (Shift $s) => ShiftPresenter::shift($s) + [
            'uncovered' => in_array($s->id, $coverage['uncovered'], true),
            'closed' => $closures->first(fn ($c) => $c->shift_id === $s->id)?->reason,
            'people' => $days->where('shift_id', $s->id)->sortBy('employee.name')->map(fn (ShiftDay $d) => ShiftPresenter::person($d, $status[$d->id]))->values(),
        ])->values();

        return Inertia::render('Gym/Shifts/Today', [
            'date' => $date->toDateString(),
            'today' => RosterService::today()->toDateString(),
            'shifts' => $shifts,
            'gaps' => $coverage['gaps'],
            'closed' => $closures->firstWhere('shift_id', null)?->only(['id', 'reason']),
            'pending' => ShiftRequest::where('status', ShiftRequest::PENDING)->count(),
            'can' => ['manage' => $request->user()->can('staff_shifts.manage')],
        ]);
    }

    /** «الجدول»: a week (from Saturday) or a month of cells, the weekly roster, the shifts, the closed days. */
    public function index(Request $request, ShiftStatus $statuses): Response
    {
        $anchor = $this->dateFrom($request);
        $view = $request->query('view') === 'month' ? 'month' : 'week';
        [$from, $to] = $view === 'month'
            ? [$anchor->startOfMonth(), $anchor->endOfMonth()->startOfDay()]
            : [$anchor->subDays(($anchor->dayOfWeek + 1) % 7), $anchor->subDays(($anchor->dayOfWeek + 1) % 7)->addDays(6)];

        $days = ShiftDay::with('employee:id,name')->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where('status', '!=', ShiftDay::CANCELLED)->get();
        $cells = $days->groupBy(fn (ShiftDay $d) => $d->date->toDateString().'|'.$d->shift_id)
            ->map(fn ($rows) => $rows->sortBy('employee.name')->map(fn (ShiftDay $d) => ShiftPresenter::person($d))->values());
        $dates = [];
        $uncovered = [];
        for ($d = $from; $d->lessThanOrEqualTo($to); $d = $d->addDay()) {
            $dates[] = $d->toDateString();
            $coverage = $statuses->coverage($d, $days->filter(fn (ShiftDay $row) => $row->date->equalTo($d)));
            $uncovered[$d->toDateString()] = ['shifts' => $coverage['uncovered'], 'gaps' => $coverage['gaps']];
        }

        // The weekly roster as it stands going forward: the lines with no end.
        $pattern = ShiftPattern::whereNull('effective_to')->get()
            ->groupBy(fn (ShiftPattern $l) => $l->shift_id.'|'.$l->weekday)
            ->map(fn ($lines) => $lines->pluck('employee_id')->unique()->values());

        return Inertia::render('Gym/Shifts/Roster', [
            'view' => $view,
            'date' => $anchor->toDateString(),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'today' => RosterService::today()->toDateString(),
            'dates' => $dates,
            'shifts' => Shift::orderBy('archived_at')->orderBy('starts_at')->get()->map(fn (Shift $s) => ShiftPresenter::shift($s))->values(),
            'cells' => $cells,
            'uncovered' => $uncovered,
            'closures' => ShiftClosure::whereBetween('date', [$from->toDateString(), $to->toDateString()])->get()
                ->map(fn (ShiftClosure $c) => ['id' => $c->id, 'date' => $c->date->toDateString(), 'shift_id' => $c->shift_id, 'reason' => $c->reason])->values(),
            'pattern' => $pattern,
            'employees' => Employee::where('status', '!=', 'terminated')->orderBy('name')->get(['id', 'name', 'status', 'user_id'])
                ->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->name, 'status' => $e->status, 'has_account' => $e->user_id !== null])->values(),
            'can' => ['manage' => $request->user()->can('staff_shifts.manage')],
        ]);
    }

    /**
     * Who is on a shift on each weekday, from a date after today (today changes through its own cell): one weekday
     * (weekday + employee_ids) or the whole week at once (days: weekday => employee ids; only the weekdays that differ
     * from the roster now are changed).
     */
    public function pattern(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'shift_id' => ['required', 'integer', TenantRule::exists('gym_shifts')->whereNull('archived_at')->where('kind', Shift::WORK)],
            'weekday' => ['required_without:days', 'integer', 'between:0,6'],
            'employee_ids' => ['required_with:weekday', 'array'],
            'employee_ids.*' => ['integer', $this->inService()],
            'days' => ['required_without:weekday', 'array'],
            'days.*' => ['array'],
            'days.*.*' => ['integer', $this->inService()],
            'from' => ['required', 'date', 'after:today'],
        ], ['from.after' => 'يسري الجدول الثابت من الغد أو بعده؛ لتغيير اليوم غيّري خانته.'], ['from' => 'يسري من', 'employee_ids.*' => 'الموظفة', 'days.*.*' => 'الموظفة']);

        $shift = Shift::findOrFail($data['shift_id']);
        $from = CarbonImmutable::parse($data['from']);
        $wanted = isset($data['days'])
            ? collect($data['days'])->filter(fn ($ids, $day) => is_numeric($day) && $day >= 0 && $day <= 6)->map(fn ($ids) => array_map('intval', $ids))->all()
            : [(int) $data['weekday'] => array_map('intval', $data['employee_ids'])];

        $manual = 0;
        $changed = 0;
        foreach ($wanted as $weekday => $ids) {
            $now = ShiftPattern::where('shift_id', $shift->id)->where('weekday', $weekday)->whereNull('effective_to')->pluck('employee_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            sort($ids);
            if ($now === array_values(array_unique($ids))) {
                continue;
            }
            $manual += $this->roster->manualRowsAffected($shift, (int) $weekday, $from);
            $this->roster->setPattern($shift, (int) $weekday, $ids, $from, $request->user());
            $changed++;
        }

        return back()->with('success', $changed ? 'حُفظ الجدول الثابت من '.$from->toDateString().'.' : 'لا تغيير في الجدول الثابت.')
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

    private function dateFrom(Request $request): CarbonImmutable
    {
        $date = $request->query('date');

        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? CarbonImmutable::parse($date, Shift::zone())->startOfDay() : RosterService::today();
    }

    /** An employee file of this club still in service (active or on leave). */
    private function inService()
    {
        return TenantRule::exists('gym_employees')->whereIn('status', array_keys(array_diff_key(Employee::STATUSES, ['terminated' => true])));
    }
}
