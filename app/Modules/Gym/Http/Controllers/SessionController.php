<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\ClubTime;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Events\ClassSessionChanged;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\BookingService;
use App\Modules\Gym\Services\ScheduleService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Dated class sessions: week view, roster, one-off classes, cancellation. */
class SessionController extends Controller
{
    /** A class set at a time already gone, in the desk's words rather than «تاريخًا بعد الآن». */
    private const PAST_START = ['starts_at.after' => 'اختر موعدًا لم يمضِ بعد.'];

    public function index(Request $request): Response
    {
        $weekStart = CarbonImmutable::parse($request->string('week')->toString() ?: 'today')->startOfWeek(CarbonImmutable::SATURDAY);

        return Inertia::render('Gym/Sessions/Index', [
            'week' => $weekStart->toDateString(),
            // The club's day (Asia/Muscat), not the device's: «هذا الأسبوع», the highlighted day, a new class's date.
            'today' => CarbonImmutable::today()->toDateString(),
            'sessions' => BranchContext::scope(ClassSession::with(['program:id,name,color', 'trainer:id,name']))
                ->between($weekStart, $weekStart->addWeek())
                ->when($request->integer('trainer_id'), fn ($q, $id) => $q->where('trainer_id', $id))
                ->when($request->integer('program_id'), fn ($q, $id) => $q->where('program_id', $id))
                ->orderBy('starts_at')->get()->map(fn ($s) => GymPresenter::session($s)),
            'programs' => Program::where('is_active', true)->orderBy('name')->get(['id', 'name', 'color', 'duration_minutes', 'default_capacity']),
            'trainers' => Trainer::where('is_active', true)->orderBy('name')->get(['id', 'name', 'role']),
            'filters' => $request->only('trainer_id', 'program_id'),
            'own_trainer_id' => $this->rosterLimitedTo($request),
        ]);
    }

    public function show(Request $request, ClassSession $session): Response
    {
        $limit = $this->rosterLimitedTo($request);
        abort_if($limit !== null && $session->trainer_id !== $limit, 403);

        $session->load(['program:id,name,color', 'trainer:id,name']);

        return Inertia::render('Gym/Sessions/Show', [
            'session' => GymPresenter::session($session) + ['cancel_reason' => $session->cancel_reason],
            'bookings' => Booking::with('member:id,full_name,member_no,phone,photo_path')->where('class_session_id', $session->id)
                ->orderByRaw("case status when 'cancelled' then 1 else 0 end")->orderBy('id')->get()
                ->map(fn (Booking $b) => $b->only('id', 'status', 'source', 'consumed_session', 'cancel_reason') + [
                    'member' => $b->member?->only('id', 'full_name', 'member_no', 'phone'),
                    'attended_at' => $b->attended_at?->format('H:i'), 'created_at' => $b->created_at->format('Y-m-d H:i'),
                ]),
            'trainers' => Trainer::where('is_active', true)->orderBy('name')->get(['id', 'name', 'role']),
            // The club's clock, not the device's: whether the class is still ahead and its attendance open.
            'now' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * A trainer (without classes.manage) sees the whole timetable but only her own rosters,
     * the same rule as the trainer panel and attendance marking. Null means no limit.
     */
    private function rosterLimitedTo(Request $request): ?int
    {
        $user = $request->user();

        return $user->isTrainer() && ! $user->can('classes.manage') ? ($user->trainer?->id ?? 0) : null;
    }

    /** One-off session outside the weekly timetable (workshop, extra class). */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            // A program of this club, and not a paused one: it takes no new class (#140). The two are told apart.
            'program_id' => ['required', TenantRule::exists('gym_programs'), function (string $attribute, mixed $value, Closure $fail) {
                if (is_scalar($value) && ctype_digit((string) $value) && Program::whereKey((int) $value)->where('is_active', false)->exists()) {
                    $fail(SiteLanguage::word('البرنامج موقوف؛ لا تُضاف له حصص جديدة.'));
                }
            }],
            'trainer_id' => ['nullable', TenantRule::exists('gym_trainers')],
            'starts_at' => ['required', 'date', 'after:now'],
            'duration_minutes' => ['required', 'integer', 'min:10', 'max:300'],
            'capacity' => ['required', 'integer', 'min:1', 'max:500'],
            'room' => ['nullable', 'string', 'max:60'],
        ], self::PAST_START);
        $start = CarbonImmutable::parse($data['starts_at']);
        $end = $start->addMinutes((int) $data['duration_minutes']);

        DB::transaction(function () use ($data, $start, $end) {
            app(ScheduleService::class)->assertTrainerFreeForSession($data['trainer_id'] ?? null, $start, $end);

            ClassSession::create([
                'branch_id' => app(BranchContext::class)->assign(),
                'program_id' => $data['program_id'],
                'trainer_id' => $data['trainer_id'] ?? null,
                'starts_at' => $start,
                'ends_at' => $end,
                'capacity' => (int) $data['capacity'],
                'room' => $data['room'] ?? null,
            ]);
        });

        return back()->with('success', 'تمت إضافة الحصة.');
    }

    public function generate(ScheduleService $schedule): RedirectResponse
    {
        $count = $schedule->generate();
        $skipped = $schedule->skipped();

        return back()->with('success', "تم توليد {$count} حصة قادمة من الجدول الأسبوعي."
            .($skipped ? " لم تُنشأ {$skipped} لأن المدرب لديه جلسة تدريب شخصي في وقتها (انظر التنبيهات)." : ''));
    }

    public function cancel(Request $request, ClassSession $session, BookingService $bookings): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $booked = Booking::where('class_session_id', $session->id)->where('status', Booking::BOOKED)->count();
        $bookings->cancelSession($session, $data['reason']);

        return back()->with('success', $booked > 0 ? 'تم إلغاء الحصة وإبلاغ المحجوزات فيها، وعادت الحصة إلى أرصدتهن.' : 'تم إلغاء الحصة، ولم يكن عليها حجوزات.');
    }

    /** Change trainer, room, capacity or time of a single session; booked members are notified. */
    public function update(Request $request, ClassSession $session): RedirectResponse
    {
        $data = $request->validate([
            'trainer_id' => ['nullable', TenantRule::exists('gym_trainers')],
            'room' => ['nullable', 'string', 'max:60'],
            'capacity' => ['required', 'integer', 'min:1', 'max:500'],
            'starts_at' => ['required', 'date', 'after:now'],
        ], self::PAST_START);

        return DB::transaction(fn () => $this->applyUpdate($this->lockedForEdit($session, (int) $data['capacity']), $data));
    }

    /**
     * The session re-read under its row lock, the one BookingService::book takes: a booking made meanwhile waits for
     * this edit or is counted by it, so the capacity never goes below the bookings already confirmed.
     */
    private function lockedForEdit(ClassSession $session, int $capacity): ClassSession
    {
        $session = ClassSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

        if ($session->status !== ClassSession::SCHEDULED) {
            throw new BusinessRuleException('session.closed', 'لا يمكن تعديل حصة ملغاة أو منتهية.');
        }
        if ($capacity < $session->booked_count) {
            throw new BusinessRuleException('session.capacity', 'السعة أقل من عدد الحجوزات الحالي ('.$session->booked_count.').', 'capacity');
        }

        return $session;
    }

    /** The edit itself, inside update's transaction, on the locked session. */
    private function applyUpdate(ClassSession $session, array $data): RedirectResponse
    {
        $start = CarbonImmutable::parse($data['starts_at']);
        // Two classes of one timetable line at one time are one class twice.
        if ($session->class_schedule_id && ! $start->equalTo($session->starts_at) && ClassSession::where('class_schedule_id', $session->class_schedule_id)
            ->whereKeyNot($session->id)->where(fn ($q) => $q->where('starts_at', $start)->orWhere('slot_starts_at', $start))->exists()) {
            throw new BusinessRuleException('session.slot_taken', 'في هذا الموعد حصة أخرى من الجدول نفسه.', 'starts_at');
        }
        $duration = (int) $session->starts_at->diffInMinutes($session->ends_at);
        // Read before the save: the members' message names the class as they booked it, then its new time.
        $previousStart = $session->starts_at->toImmutable();
        $changes = [];
        if (! $start->equalTo($session->starts_at)) {
            $changes[] = 'الموعد الجديد '.ClubTime::day($start).' الساعة '.ClubTime::clock($start);
        }
        if ((int) ($data['trainer_id'] ?? 0) !== (int) $session->trainer_id) {
            $changes[] = 'المدرب: '.(Trainer::find($data['trainer_id'] ?? null)?->name ?? '—');
        }
        if (($data['room'] ?? null) !== $session->room && ! empty($data['room'])) {
            $changes[] = 'القاعة: '.$data['room'];
        }

        DB::transaction(function () use ($session, $data, $start, $duration) {
            $this->assertTrainerFreeAfterEdit($session, $data['trainer_id'] ?? null, $start, $start->addMinutes($duration));

            $session->forceFill([
                'trainer_id' => $data['trainer_id'] ?? null,
                'room' => $data['room'] ?? null,
                'capacity' => $data['capacity'],
                'starts_at' => $start,
                'ends_at' => $start->addMinutes($duration),
            ])->save();
        });

        $notified = $changes && app(TenantContext::class)->require()->setting('notify_class_changes', true);
        if ($notified) {
            ClassSessionChanged::dispatch($session, implode('، ', $changes), $previousStart);
        }
        // Told only when someone is booked and the club sends these messages.
        $told = $notified && Booking::where('class_session_id', $session->id)->where('status', Booking::BOOKED)->exists();

        return back()->with('success', 'تم تعديل الحصة'.($told ? ' وإبلاغ المحجوزات فيها.' : '.'));
    }

    /**
     * A new time or a new trainer: that trainer must be free then (the session itself aside). An edit that keeps both
     * checks nothing, so an older overlap never blocks a change of room or capacity.
     */
    private function assertTrainerFreeAfterEdit(ClassSession $session, ?int $trainerId, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $moved = ! $start->equalTo($session->starts_at);
        if (! $moved && (int) $trainerId === (int) $session->trainer_id) {
            return;
        }

        app(ScheduleService::class)->assertTrainerFreeForSession($trainerId, $start, $end, $session->id, $moved ? 'starts_at' : 'trainer_id');
    }
}
