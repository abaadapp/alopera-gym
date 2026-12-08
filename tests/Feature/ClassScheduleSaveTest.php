<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Trainer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use RuntimeException;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * CLS-01: the class forms send what was typed in «المدة (دقيقة)» as text. A weekly slot and an extra class must save
 * with their classes at the right end time, and a slot whose classes cannot be built must not be saved half-way.
 */
class ClassScheduleSaveTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** @return array<string, mixed> the weekly-slot form as the browser sends it after editing: numbers as text */
    private function slotForm(int $programId, array $overrides = []): array
    {
        return $overrides + [
            'program_id' => $programId,
            'trainer_id' => null,
            'weekday' => (string) now()->addDays(2)->dayOfWeek,
            'starts_at' => '18:00',
            'duration_minutes' => '45',
            'capacity' => '12',
            'room' => 'A',
            'is_active' => true,
        ];
    }

    /** @return Collection<int, ClassSession> */
    private function futureSessions($club, int $slotId)
    {
        return $this->asTenant($club, fn () => ClassSession::where('class_schedule_id', $slotId)
            ->where('status', ClassSession::SCHEDULED)->where('starts_at', '>', now())->orderBy('starts_at')->get());
    }

    public function test_a_weekly_slot_with_a_typed_duration_is_saved_with_its_classes(): void
    {
        $club = $this->club();
        $program = $this->program($club);

        $this->actingAs($this->owner($club))->post(route('club.schedule.store'), $this->slotForm($program->id))
            ->assertRedirect()->assertSessionHasNoErrors();

        $slot = $this->asTenant($club, fn () => ClassSchedule::sole());
        $this->assertSame(45, $slot->duration_minutes);
        $this->assertSame(12, $slot->capacity);

        $sessions = $this->futureSessions($club, $slot->id);
        $this->assertNotEmpty($sessions);
        foreach ($sessions as $s) {
            $this->assertSame('18:00', $s->starts_at->format('H:i'));
            $this->assertSame('18:45', $s->ends_at->format('H:i'));
            $this->assertSame(12, $s->capacity);
        }
    }

    public function test_editing_a_slot_duration_rebuilds_its_unbooked_classes_and_keeps_booked_ones(): void
    {
        $club = $this->club();
        $program = $this->program($club);
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.schedule.store'), $this->slotForm($program->id, ['duration_minutes' => 60, 'capacity' => 12]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $slot = $this->asTenant($club, fn () => ClassSchedule::sole());
        $sessions = $this->futureSessions($club, $slot->id);
        $this->assertGreaterThanOrEqual(2, $sessions->count());

        // One class already has a booking: it keeps its time (ScheduleService::sync's rule).
        $booked = $sessions->first();
        $this->asTenant($club, fn () => $booked->forceFill(['booked_count' => 1])->save());

        $this->actingAs($owner)->put(route('club.schedule.update', $slot), $this->slotForm($program->id, ['duration_minutes' => '90', 'capacity' => '15']))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(90, $this->asTenant($club, fn () => $slot->fresh()->duration_minutes));
        $after = $this->futureSessions($club, $slot->id);
        $this->assertSame($sessions->count(), $after->count());
        foreach ($after as $s) {
            if ($s->id === $booked->id) {
                $this->assertSame('19:00', $s->ends_at->format('H:i'), 'A booked class keeps its time.');
                $this->assertSame(15, $s->capacity);

                continue;
            }
            $this->assertSame('19:30', $s->ends_at->format('H:i'), 'An unbooked class is rebuilt with the new duration.');
            $this->assertSame(15, $s->capacity);
        }
    }

    public function test_a_failure_while_building_classes_leaves_no_half_saved_slot(): void
    {
        $club = $this->club();
        $program = $this->program($club);
        $owner = $this->owner($club);

        ClassSession::creating(function () {
            throw new RuntimeException('generation failed');
        });

        $this->actingAs($owner)->post(route('club.schedule.store'), $this->slotForm($program->id))->assertServerError();
        $this->assertSame(0, $this->asTenant($club, fn () => ClassSchedule::count()));

        // A slot saved before keeps its old values when an edit fails half-way.
        $slot = $this->asTenant($club, fn () => ClassSchedule::create([
            'program_id' => $program->id, 'weekday' => now()->addDays(2)->dayOfWeek, 'starts_at' => '18:00',
            'duration_minutes' => 60, 'capacity' => 12, 'valid_from' => today(),
        ]));
        $this->actingAs($owner)->put(route('club.schedule.update', $slot), $this->slotForm($program->id, ['duration_minutes' => '30']))
            ->assertServerError();
        $this->assertSame(60, $this->asTenant($club, fn () => $slot->fresh()->duration_minutes));
    }

    public function test_a_slot_that_failed_does_not_block_the_trainer_on_the_next_try(): void
    {
        $club = $this->club();
        $program = $this->program($club);
        $owner = $this->owner($club);
        $trainer = $this->asTenant($club, fn () => Trainer::create(['name' => 'Coach']));

        $fail = true;
        ClassSession::creating(function () use (&$fail) {
            if ($fail) {
                throw new RuntimeException('generation failed');
            }
        });
        $this->actingAs($owner)->post(route('club.schedule.store'), $this->slotForm($program->id, ['trainer_id' => $trainer->id]))->assertServerError();
        $fail = false;

        $this->actingAs($owner)->post(route('club.schedule.store'), $this->slotForm($program->id, ['trainer_id' => $trainer->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asTenant($club, fn () => ClassSchedule::count()));
    }

    public function test_an_extra_class_with_a_typed_duration_is_saved_with_the_right_end_time(): void
    {
        $club = $this->club();
        $program = $this->program($club);
        $start = CarbonImmutable::now()->addDays(3)->setTime(17, 0);

        $this->actingAs($this->owner($club))->post(route('club.sessions.store'), [
            'program_id' => $program->id,
            'trainer_id' => null,
            'starts_at' => $start->format('Y-m-d H:i'),
            'duration_minutes' => '50',
            'capacity' => '8',
            'room' => null,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = $this->asTenant($club, fn () => ClassSession::sole());
        $this->assertSame('17:00', $session->starts_at->format('H:i'));
        $this->assertSame('17:50', $session->ends_at->format('H:i'));
        $this->assertSame(8, $session->capacity);
    }
}
