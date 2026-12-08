<?php

namespace App\Modules\Gym\Services;

use App\Core\Support\BusinessRuleException;
use App\Core\Tenancy\TenantContext;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\PtSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Turns the weekly timetable into dated class sessions and keeps them in sync.
 */
final class ScheduleService
{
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
     */
    public function generate(?int $weeks = null, ?CarbonImmutable $from = null): int
    {
        $tenant = $this->tenants->require();
        $weeks ??= (int) $tenant->setting('class_session_weeks_ahead', 4);
        $from ??= CarbonImmutable::today();
        $until = $from->addWeeks($weeks);
        $created = 0;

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

    public function generateFor(ClassSchedule $schedule, CarbonImmutable $from, CarbonImmutable $until): int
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
                    $session = DB::transaction(fn () => Program::whereKey($schedule->program_id)->sharedLock()->value('is_active')
                        ? ClassSession::createOrFirst(['class_schedule_id' => $schedule->id, 'slot_starts_at' => $startsAt], [
                            'starts_at' => $startsAt,
                            'branch_id' => $schedule->branch_id,
                            'program_id' => $schedule->program_id,
                            'trainer_id' => $schedule->trainer_id,
                            'ends_at' => $startsAt->addMinutes((int) $schedule->duration_minutes),
                            'capacity' => $schedule->capacity,
                            'room' => $schedule->room,
                            'status' => ClassSession::SCHEDULED,
                        ])
                        : null);
                    if ($session === null) {
                        return $created;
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
                    CarbonImmutable::today()->addWeeks((int) $this->tenants->require()->setting('class_session_weeks_ahead', 4))
                );
            }
        });
    }
}
