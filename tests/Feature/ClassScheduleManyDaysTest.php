<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Trainer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * One class on several days at once (owner's decision, 2026-12-10): the weekly timetable's form takes the days the
 * class repeats on, and saves one slot per day with its classes ahead. A trainer busy at that time on any one of the
 * days saves none, and the message names the day.
 */
class ClassScheduleManyDaysTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function form(int $programId, array $overrides = []): array
    {
        return $overrides + ['program_id' => $programId, 'trainer_id' => null, 'starts_at' => '18:00', 'duration_minutes' => '45', 'capacity' => '12', 'room' => 'A', 'is_active' => true];
    }

    public function test_one_class_is_added_to_every_day_chosen_with_its_classes_ahead(): void
    {
        $club = $this->club();
        $program = $this->program($club);

        $this->actingAs($this->owner($club))->post(route('club.schedule.store'), $this->form($program->id, ['weekdays' => ['6', '1', '3']]))
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'أُضيفت الحصة إلى 3 أيام وتولّدت مواعيدها القادمة.');

        $this->asTenant($club, function () {
            $this->assertSame([1, 3, 6], ClassSchedule::orderBy('weekday')->pluck('weekday')->all());
            foreach (ClassSchedule::all() as $slot) {
                $this->assertSame(['18:00', 45, 12, 'A'], [substr($slot->starts_at, 0, 5), $slot->duration_minutes, $slot->capacity, $slot->room]);
                $this->assertTrue(ClassSession::where('class_schedule_id', $slot->id)->where('starts_at', '>', now())->exists());
            }
        });
    }

    public function test_a_trainer_busy_on_one_of_the_days_saves_none_and_the_day_is_named(): void
    {
        $club = $this->club();
        $program = $this->program($club);
        $owner = $this->owner($club);
        $trainer = $this->asTenant($club, fn () => Trainer::create(['name' => 'الكوتش ريم']));
        $this->actingAs($owner)->post(route('club.schedule.store'), $this->form($program->id, ['weekdays' => [1], 'trainer_id' => $trainer->id, 'starts_at' => '18:15']))
            ->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('club.schedule.store'), $this->form($program->id, ['weekdays' => [6, 1, 3], 'trainer_id' => $trainer->id]))
            ->assertSessionHasErrors(['trainer_id' => 'المدرب لديه حصة أخرى في نفس الوقت يوم الاثنين.']);

        $this->asTenant($club, fn () => $this->assertSame(1, ClassSchedule::count()));
    }

    public function test_at_least_one_day_and_no_day_twice(): void
    {
        $club = $this->club();
        $program = $this->program($club);
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.schedule.store'), $this->form($program->id, ['weekdays' => []]))->assertSessionHasErrors('weekdays');
        $this->actingAs($owner)->post(route('club.schedule.store'), $this->form($program->id, ['weekdays' => [1, 1]]))->assertSessionHasErrors('weekdays.1');
        $this->actingAs($owner)->post(route('club.schedule.store'), $this->form($program->id, ['weekdays' => [7]]))->assertSessionHasErrors('weekdays.0');
        $this->asTenant($club, fn () => $this->assertSame(0, ClassSchedule::count()));
    }

    public function test_one_day_as_before_still_works(): void
    {
        $club = $this->club();
        $program = $this->program($club);

        $this->actingAs($this->owner($club))->post(route('club.schedule.store'), $this->form($program->id, ['weekday' => '2']))
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'تمت إضافة الحصة للجدول وتوليد مواعيدها القادمة.');
        $this->asTenant($club, fn () => $this->assertSame([2], ClassSchedule::pluck('weekday')->all()));
    }
}
