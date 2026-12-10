<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\ScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The weekly class timetable. */
class ScheduleController extends Controller
{
    public function __construct(private readonly ScheduleService $schedule) {}

    public function index(): Response
    {
        return Inertia::render('Gym/Schedule/Index', [
            'slots' => BranchContext::scope(ClassSchedule::with(['program:id,name,color', 'trainer:id,name']))->orderBy('weekday')->orderBy('starts_at')->get()
                ->map(fn (ClassSchedule $s) => $s->only('id', 'weekday', 'duration_minutes', 'capacity', 'room', 'is_active', 'program_id', 'trainer_id', 'branch_id') + [
                    'starts_at' => substr($s->starts_at, 0, 5),
                    'program' => $s->program?->name, 'color' => $s->program?->color, 'trainer' => $s->trainer?->name,
                    'valid_from' => $s->valid_from->toDateString(), 'valid_until' => $s->valid_until?->toDateString(),
                ]),
            'programs' => Program::where('is_active', true)->orderBy('name')->get(['id', 'name', 'color', 'duration_minutes', 'default_capacity']),
            'trainers' => Trainer::where('is_active', true)->orderBy('name')->get(['id', 'name', 'role']),
            'branches' => app(BranchContext::class)->choices(),
        ]);
    }

    /**
     * One day (weekday), or the same class on several days at once (weekdays, owner's decision 2026-12-10): one slot per
     * day, all or none.
     */
    public function store(Request $request): RedirectResponse
    {
        if (! $request->has('weekdays')) {
            $this->schedule->save($this->validated($request));

            return back()->with('success', 'تمت إضافة الحصة للجدول وتوليد مواعيدها القادمة.');
        }

        $data = $this->validated($request, many: true);
        $days = array_map('intval', $data['weekdays']);
        unset($data['weekdays']);
        $this->schedule->saveOnDays($data, $days);

        return back()->with('success', count($days) === 1
            ? 'تمت إضافة الحصة للجدول وتوليد مواعيدها القادمة.'
            : 'أُضيفت الحصة إلى '.count($days).' أيام وتولّدت مواعيدها القادمة.');
    }

    public function update(Request $request, ClassSchedule $schedule): RedirectResponse
    {
        $this->schedule->save($this->validated($request), $schedule);

        return back()->with('success', 'تم تحديث الجدول. الحصص المحجوزة احتفظت بموعدها.');
    }

    public function destroy(ClassSchedule $schedule): RedirectResponse
    {
        $this->schedule->deactivate($schedule);

        return back()->with('success', 'تم إيقاف الحصة. المواعيد غير المحجوزة حُذفت؛ المحجوزة تبقى حتى تُلغى يدويًا.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $many = false): array
    {
        $days = $many
            ? ['weekdays' => ['required', 'array', 'min:1', 'max:7'], 'weekdays.*' => ['required', 'integer', 'between:0,6', 'distinct']]
            : ['weekday' => ['required', 'integer', 'between:0,6']];
        $data = $request->validate($days + [
            // Not a deleted program: its slot would make no class and only hold its trainer's hour.
            'program_id' => ['required', TenantRule::exists('gym_programs')->whereNull('deleted_at')],
            'trainer_id' => ['nullable', TenantRule::exists('gym_trainers')],
            'branch_id' => ['nullable', ...app(BranchContext::class)->rule()],
            'starts_at' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:10', 'max:300'],
            'capacity' => ['required', 'integer', 'min:1', 'max:500'],
            'room' => ['nullable', 'string', 'max:60'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'is_active' => ['boolean'],
        ], [], ['weekdays' => 'الأيام', 'weekdays.*' => 'اليوم']);
        $data['valid_from'] ??= today()->toDateString();
        // The form sends what was typed as text («45»); Carbon needs numbers to build the classes.
        foreach (['weekday', 'duration_minutes', 'capacity'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (int) $data[$key];
            }
        }

        return $data;
    }
}
