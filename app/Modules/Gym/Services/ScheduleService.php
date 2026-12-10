<?php

namespace App\Modules\Gym\Services;

use App\Core\Notifications\StaffAlerts;
use App\Core\Support\BusinessRuleException;
use App\Core\Tenancy\TenantContext;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\PtSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Turns the weekly timetable into dated class sessions and keeps them in sync.
 */
final class ScheduleService
{
    /** Classes the last generate() left out because their trainer had a personal-training session then. */
    private int $skipped = 0;

    public function __construct(private readonly TenantContext $tenants) {}

    /**
     * Create or edit a timetable slot and rebuild its classes in one transaction: if the classes cannot be built,
     * the slot is not saved either (a half-saved slot without classes would then block its own trainer).
     *
     * @param  array<string, mixed>  $data
     */
    public function save(array $data, ?ClassSchedule $schedule = null): ClassSchedule
    {
        return DB::transaction(function () use ($data, $schedule) {
            $this->assertNoTrainerClash($data, $schedule?->id);
            $schedule ??= new ClassSchedule;
            $schedule->fill($data)->save();
            $this->sync($schedule);

            return $schedule;
        });
    }

    /** Carbon's weekday (0 Sunday … 6 Saturday) in Arabic, for the messages. */
    public const DAY_NAMES = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    /**
     * The same class on several days (owner's decision, 2026-12-10): one slot per day, each with its classes ahead. All
     * or none: a trainer busy at that time on any one of the days saves none, and the message names the day.
     *
     * @param  list<int>  $weekdays
     * @return list<ClassSchedule>
     */
    public function saveOnDays(array $data, array $weekdays): array
    {
        return DB::transaction(function () use ($data, $weekdays) {
            foreach ($weekdays as $day) {
                try {
                    $this->assertNoTrainerClash(['weekday' => $day] + $data);
                } catch (BusinessRuleException $e) {
                    throw new BusinessRuleException($e->rule, rtrim($e->getMessage(), '.').' يوم '.self::DAY_NAMES[$day].'.', $e->field);
                }
            }

            return array_map(fn (int $day) => $this->save(['weekday' => $day] + $data), $weekdays);
        });
    }

    /** Stop a slot: its unbooked future classes go, booked ones stay until cancelled by hand. */
    public function deactivate(ClassSchedule $schedule): void
    {
        DB::transaction(function () use ($schedule) {
            $schedule->update(['is_active' => false]);
            $this->sync($schedule);
        });
    }

    /** Refuse a slot that double-books the trainer on the same weekday. */
    public function assertNoTrainerClash(array $data, ?int $ignoreId = null): void
    {
        if (empty($data['trainer_id'])) {
            return;
        }

        $start = CarbonImmutable::parse('2000-01-01 '.$data['starts_at']);
        $end = $start->addMinutes((int) $data['duration_minutes']);

        $clash = ClassSchedule::where('trainer_id', $data['trainer_id'])
            ->where('weekday', $data['weekday'])
            ->where('is_active', true)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->get()
            ->first(function (ClassSchedule $s) use ($start, $end) {
                $sStart = CarbonImmutable::parse('2000-01-01 '.$s->starts_at);
                $sEnd = $sStart->addMinutes((int) $s->duration_minutes);

                return $sStart->lt($end) && $sEnd->gt($start);
            });

        if ($clash) {
            throw new BusinessRuleException('schedule.trainer_clash', 'المدرب لديه حصة أخرى في نفس الوقت.', 'trainer_id');
        }
    }

    /**
     * A dated class (one-off, moved, or given to another trainer) needs its trainer free: no other scheduled class of
     * hers and no scheduled personal-training session overlaps it (ending as the other starts is not an overlap). The
     * dated sessions are what counts, not the weekly timetable: the timetable's classes are made as sessions ahead of
     * time, and one cancelled or moved no longer holds the trainer. Takes the trainer's lock — the one
     * PtService::schedule takes — until the caller's transaction ends, so two classes, or a class and a PT session,
     * made at once for one trainer cannot both pass. A class without a trainer never clashes.
     */
    public function assertTrainerFreeForSession(?int $trainerId, CarbonImmutable $start, CarbonImmutable $end, ?int $ignoreSessionId = null, string $field = 'trainer_id'): void
    {
        if (! $trainerId) {
            return;
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The trainer lock only lasts inside a transaction.');
        }
        DB::select('select pg_advisory_xact_lock(?, ?)', [PtService::TRAINER_LOCKS, $trainerId]);

        $class = ClassSession::with('program:id,name')->where('trainer_id', $trainerId)->where('status', ClassSession::SCHEDULED)
            ->when($ignoreSessionId, fn ($q) => $q->whereKeyNot($ignoreSessionId))
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->orderBy('starts_at')->first();
        if ($class) {
            throw new BusinessRuleException('session.trainer_busy', 'المدرب لديه حصة أخرى في هذا الوقت: '
                .($class->program?->name ?? 'حصة').' '.$class->starts_at->format('Y/m/d H:i').'–'.$class->ends_at->format('H:i').'.', $field);
        }

        $pt = PtSession::where('trainer_id', $trainerId)->where('status', PtSession::SCHEDULED)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->orderBy('starts_at')->first();
        if ($pt) {
            throw new BusinessRuleException('session.trainer_busy', 'المدرب لديه جلسة تدريب شخصي في هذا الوقت: '
                .$pt->starts_at->format('Y/m/d H:i').'–'.$pt->ends_at->format('H:i').'.', $field);
        }
    }

    /**
     * Create the missing sessions from today to N weeks ahead. Idempotent:
     * running it twice creates nothing new.
     *
     * A class whose trainer has a personal-training session at that time (booked after the slot was saved, in a week
     * the timetable had not reached yet) is left out, not made on top of it: the run goes on with the others, and
     * the staff who manage classes hear of it in the bell, once (StaffAlerts::classSkipped). The hour stays free in
     * the timetable, so once the PT session is cancelled or moved the next run makes the class. skipped() counts them.
     */
    public function generate(?int $weeks = null, ?CarbonImmutable $from = null): int
    {
        $tenant = $this->tenants->require();
        $weeks ??= (int) $tenant->setting('class_session_weeks_ahead', 4);
        $from ??= CarbonImmutable::today();
        $until = $from->addWeeks($weeks);
        $created = 0;
        $this->skipped = 0;

        $schedules = ClassSchedule::where('is_active', true)
            ->whereHas('program', fn ($q) => $q->where('is_active', true))
            ->where('valid_from', '<=', $until)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $from))
            ->get();

        foreach ($schedules as $schedule) {
            $created += $this->generateFor($schedule, $from, $until);
        }

        return $created;
    }

    /** How many classes the last generate() left out for a personal-training session of their trainer. */
    public function skipped(): int
    {
        return $this->skipped;
    }

    /**
     * $refuseClash: saving the slot itself (sync) refuses a class on a PT session of its trainer, naming it, so the
     * slot is not saved; the timetable's own run (generate) skips that class instead and tells the staff.
     */
    public function generateFor(ClassSchedule $schedule, CarbonImmutable $from, CarbonImmutable $until, bool $refuseClash = false): int
    {
        $created = 0;
        $date = $from->max($schedule->valid_from);
        $last = $schedule->valid_until ? $until->min($schedule->valid_until) : $until;

        while ($date->lte($last)) {
            if ($date->dayOfWeek === (int) $schedule->weekday) {
                $startsAt = CarbonImmutable::parse($date->toDateString().' '.$schedule->starts_at);

                if ($startsAt->isFuture()) {
                    // Found by the slot it was made for: a class moved to another time is not made again here.
                    $taken = ClassSession::where('class_schedule_id', $schedule->id)
                        ->where(fn ($q) => $q->where('slot_starts_at', $startsAt)->orWhere('starts_at', $startsAt))->exists();
                    if ($taken) {
                        $date = $date->addDay();

                        continue;
                    }
                    // A paused program gets no new class: checked in the same transaction as the class is made, under
                    // a share lock on the program, so a pause being saved waits for a class being made, and no class is
                    // made once it is saved. Reactivated, it goes on from its free slots (the made ones are found above).
                    // Two runs at once (the hourly job and the generate button) both find the slot free: the unique
                    // slot index lets one of them make it, the other takes the one made instead of failing.
                    // Nor a class on a personal-training session of its trainer (PtService::schedule refuses the other
                    // way round): checked under the trainer's lock, the one a PT booking takes, so one booked at the
                    // same moment waits for this class or is seen here.
                    $endsAt = $startsAt->addMinutes((int) $schedule->duration_minutes);
                    $pt = null;
                    $session = DB::transaction(function () use ($schedule, $startsAt, $endsAt, $refuseClash, &$pt) {
                        if (! Program::whereKey($schedule->program_id)->sharedLock()->value('is_active')) {
                            return null;
                        }
                        if ($pt = $this->ptClash($schedule->trainer_id, $startsAt, $endsAt)) {
                            if ($refuseClash) {
                                $this->refusePtClash($pt);
                            }

                            return false;
                        }

                        return ClassSession::createOrFirst(['class_schedule_id' => $schedule->id, 'slot_starts_at' => $startsAt], [
                            'starts_at' => $startsAt,
                            'branch_id' => $schedule->branch_id,
                            'program_id' => $schedule->program_id,
                            'trainer_id' => $schedule->trainer_id,
                            'ends_at' => $endsAt,
                            'capacity' => $schedule->capacity,
                            'room' => $schedule->room,
                            'status' => ClassSession::SCHEDULED,
                        ]);
                    });
                    if ($session === null) {
                        return $created;
                    }
                    if ($session === false) {
                        $this->skipped++;
                        $this->classSkipped($schedule, $startsAt, $pt);
                        $date = $date->addDay();

                        continue;
                    }
                    $created += $session->wasRecentlyCreated ? 1 : 0;
                }
            }
            $date = $date->addDay();
        }

        return $created;
    }

    /**
     * After the timetable slot changes: future sessions without bookings are
     * rebuilt; sessions with bookings keep their time but take the new trainer,
     * room and (never smaller than what is booked) capacity.
     *
     * For an active slot, none of its classes may land on a personal-training session of its trainer — a rebuilt
     * one, or a booked one given to a new trainer: refused with the first such session named, inside the caller's
     * transaction, so save() keeps nothing.
     */
    public function sync(ClassSchedule $schedule): void
    {
        DB::transaction(function () use ($schedule) {
            $future = ClassSession::where('class_schedule_id', $schedule->id)
                ->where('status', ClassSession::SCHEDULED)
                ->where('starts_at', '>', now())
                ->lockForUpdate()
                ->get();

            foreach ($future as $session) {
                if ($session->booked_count === 0) {
                    $session->delete();

                    continue;
                }

                if ($schedule->is_active && (int) $schedule->trainer_id !== (int) $session->trainer_id
                    && ($pt = $this->ptClash($schedule->trainer_id, $session->starts_at->toImmutable(), $session->ends_at->toImmutable()))) {
                    $this->refusePtClash($pt);
                }

                $session->forceFill([
                    'trainer_id' => $schedule->trainer_id,
                    'room' => $schedule->room,
                    'capacity' => max((int) $schedule->capacity, (int) $session->booked_count),
                ])->save();
            }

            if ($schedule->is_active) {
                $this->generateFor(
                    $schedule,
                    CarbonImmutable::today(),
                    CarbonImmutable::today()->addWeeks((int) $this->tenants->require()->setting('class_session_weeks_ahead', 4)),
                    refuseClash: true,
                );
            }
        });
    }

    /**
     * The trainer's first scheduled personal-training session overlapping this time, under her lock (the one
     * PtService::schedule takes) until the transaction ends. None for a class without a trainer.
     */
    private function ptClash(?int $trainerId, CarbonImmutable $start, CarbonImmutable $end): ?PtSession
    {
        if (! $trainerId) {
            return null;
        }
        DB::select('select pg_advisory_xact_lock(?, ?)', [PtService::TRAINER_LOCKS, $trainerId]);

        return PtSession::where('trainer_id', $trainerId)->where('status', PtSession::SCHEDULED)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->orderBy('starts_at')->first();
    }

    private function refusePtClash(PtSession $pt): never
    {
        throw new BusinessRuleException('schedule.trainer_pt_clash', 'المدرب لديه جلسة تدريب شخصي في موعد إحدى حصص هذا الجدول: '
            .$pt->starts_at->format('Y/m/d H:i').'–'.$pt->ends_at->format('H:i').'.', 'trainer_id');
    }

    private function classSkipped(ClassSchedule $schedule, CarbonImmutable $startsAt, PtSession $pt): void
    {
        Log::info('class not generated: its trainer has a PT session then', [
            'tenant_id' => $this->tenants->id(), 'class_schedule_id' => $schedule->id, 'starts_at' => $startsAt->toDateTimeString(), 'pt_session_id' => $pt->id,
        ]);
        app(StaffAlerts::class)->classSkipped($schedule, $startsAt, $pt);
    }
}
