<?php

namespace Tests\Feature;

use App\Models\StaffNotification;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftClosure;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftPattern;
use App\Modules\Gym\Services\Shifts\ShiftStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsShifts;
use Tests\TestCase;

/**
 * What management changes directly (2026-12-09): the shifts, the weekly roster, a day's people and times, a swap of two
 * cells in one step, a closed day. A past day needs a reason; everything is audited; the employee hears of her day.
 */
class ShiftRosterEditingTest extends TestCase
{
    use BuildsClubs, BuildsShifts, RefreshDatabase;

    public function test_define_a_shift_change_its_time_and_archive_it_but_never_delete_it(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.shifts.definitions.store'), ['name' => 'صباحي', 'kind' => 'work', 'starts_at' => '08:00', 'ends_at' => '12:30'])
            ->assertSessionHasNoErrors();
        $shift = $this->asTenant($club, fn () => Shift::sole());
        $ruqaya = $this->employee($club, 'رقية');
        $this->onRoster($club, $shift, $ruqaya, [3, 4]);
        $this->day($club, $shift, $ruqaya, '2026-12-09');
        $this->day($club, $shift, $ruqaya, '2026-12-10');

        $this->actingAs($owner)->post(route('club.shifts.definitions.store'), ['name' => 'خطأ', 'kind' => 'work', 'starts_at' => '12:00', 'ends_at' => '08:00'])
            ->assertSessionHasErrors('ends_at');
        $this->actingAs($owner)->put(route('club.shifts.definitions.update', $shift), ['name' => 'صباحي', 'kind' => 'work', 'starts_at' => '08:30', 'ends_at' => '12:30'])
            ->assertSessionHasNoErrors();

        $this->asTenant($club, function () {
            $this->assertSame('08:00', substr(ShiftDay::whereDate('date', '2026-12-09')->value('starts_at'), 0, 5));
            $this->assertSame('08:30', substr(ShiftDay::whereDate('date', '2026-12-10')->value('starts_at'), 0, 5));
        });

        $this->actingAs($owner)->post(route('club.shifts.definitions.archive', $shift), ['archived' => true])->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertNotNull(Shift::sole()->archived_at));
        $this->assertFalse(collect(Route::getRoutes()->getRoutes())->contains(fn ($r) => in_array('DELETE', $r->methods(), true) && str_contains($r->uri(), 'shifts/definitions')));
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'shifts.shift_archived']);
    }

    public function test_set_the_weekly_pattern_from_tomorrow_not_today(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $owner = $this->owner($club);
        $shift = $this->shift($club, 'مسائي', '16:00', '20:00');
        $omaima = $this->employee($club, 'أميمة');

        $this->actingAs($owner)->put(route('club.shifts.pattern'), ['shift_id' => $shift->id, 'weekday' => 4, 'employee_ids' => [$omaima->id], 'from' => '2026-12-09'])
            ->assertSessionHasErrors('from');
        $this->actingAs($owner)->put(route('club.shifts.pattern'), ['shift_id' => $shift->id, 'weekday' => 4, 'employee_ids' => [$omaima->id], 'from' => '2026-12-10'])
            ->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($omaima) {
            $this->assertSame(1, ShiftPattern::where('employee_id', $omaima->id)->count());
            $this->assertTrue(ShiftDay::where('employee_id', $omaima->id)->whereDate('date', '2026-12-10')->exists());
        });
    }

    public function test_assign_a_second_employee_and_warn_on_overlap(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $owner = $this->owner($club);
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $long = $this->shift($club, 'طويل', '12:00', '17:00');
        $amira = $this->employee($club, 'أميرة');
        $this->day($club, $long, $amira, '2026-12-10');

        $this->actingAs($owner)->post(route('club.shifts.days.assign'), ['shift_id' => $noon->id, 'date' => '2026-12-10', 'employee_id' => $amira->id])
            ->assertSessionHasNoErrors()->assertSessionHas('warning');

        $this->asTenant($club, fn () => $this->assertSame(ShiftDay::MANUAL, ShiftDay::where('shift_id', $noon->id)->sole()->source));
    }

    public function test_swap_two_cells_in_one_step(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $owner = $this->owner($club);
        $morning = $this->shift($club, 'صباحي', '08:00', '12:30');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $ruqaya = $this->employee($club, 'رقية');
        $amira = $this->employee($club, 'أميرة');
        $a = $this->day($club, $morning, $ruqaya, '2026-12-10');
        $b = $this->day($club, $noon, $amira, '2026-12-10');

        $this->actingAs($owner)->post(route('club.shifts.days.swap'), ['a' => $a->id, 'b' => $b->id])->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($morning, $noon, $ruqaya, $amira, $a, $b) {
            $work = fn ($shift) => ShiftDay::where('shift_id', $shift->id)->where('status', ShiftDay::WORK)->pluck('employee_id')->all();
            $this->assertSame([$amira->id], $work($morning));
            $this->assertSame([$ruqaya->id], $work($noon));
            $this->assertSame([ShiftDay::CANCELLED, ShiftDay::SWAP], [ShiftDay::find($a->id)->status, ShiftDay::find($a->id)->source]);
            $this->assertSame(ShiftDay::CANCELLED, ShiftDay::find($b->id)->status);
        });
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'shifts.days_swapped']);
    }

    public function test_swapping_two_people_of_the_same_cell_or_a_leave_day_is_refused(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $owner = $this->owner($club);
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $a = $this->day($club, $noon, $this->employee($club, 'رقية'), '2026-12-10');
        $b = $this->day($club, $noon, $this->employee($club, 'أميرة'), '2026-12-10');
        $leave = $this->day($club, $this->shift($club, 'مسائي', '16:00', '20:00'), $this->employee($club, 'أميمة'), '2026-12-10', ['status' => 'leave']);

        $this->actingAs($owner)->post(route('club.shifts.days.swap'), ['a' => $a->id, 'b' => $b->id])->assertSessionHasErrors('b');
        $this->actingAs($owner)->post(route('club.shifts.days.swap'), ['a' => $a->id, 'b' => $leave->id])->assertSessionHasErrors('b');

        $this->asTenant($club, fn () => $this->assertSame([ShiftDay::WORK, ShiftDay::WORK], [$a->fresh()->status, $b->fresh()->status]));
    }

    public function test_changing_a_past_day_requires_a_reason_and_is_audited(): void
    {
        $this->at('2026-12-10 10:00');
        $club = $this->club();
        $owner = $this->owner($club);
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $this->employee($club, 'أميرة'), '2026-12-09');

        $this->actingAs($owner)->patch(route('club.shifts.days.update', $day), ['status' => 'leave'])->assertSessionHasErrors('reason');
        $this->actingAs($owner)->patch(route('club.shifts.days.update', $day), ['status' => 'leave', 'reason' => 'مرضت ولم تبلّغ'])->assertSessionHasNoErrors();

        $this->asTenant($club, fn () => $this->assertSame([ShiftDay::LEAVE, ShiftDay::MANUAL], [$day->fresh()->status, $day->fresh()->source]));
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'shifts.day_changed']);
    }

    public function test_a_day_can_get_other_times_for_that_day_only(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');
        $day = $this->day($club, $shift, $this->employee($club, 'أميرة'), '2026-12-10');

        $this->actingAs($this->owner($club))->patch(route('club.shifts.days.update', $day), ['starts_at' => '14:00', 'ends_at' => '16:00'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner($club))->patch(route('club.shifts.days.update', $day), ['starts_at' => '17:00', 'ends_at' => '16:00'])->assertSessionHasErrors('ends_at');

        $this->asTenant($club, function () use ($day, $shift) {
            $this->assertSame('14:00', substr($day->fresh()->starts_at, 0, 5));
            $this->assertSame('13:00', substr($shift->fresh()->starts_at, 0, 5));
        });
    }

    public function test_close_the_club_for_a_day_and_reopen_it(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $owner = $this->owner($club);
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $this->employee($club, 'أميرة'), '2026-12-18');
        $state = fn () => $this->asTenant($club, fn () => app(ShiftStatus::class)->for(collect([$day->fresh()]))[$day->id]['state']);

        $this->actingAs($owner)->post(route('club.shifts.closures.store'), ['date' => '2026-12-18', 'reason' => 'العيد الوطني'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $state());
        $this->actingAs($owner)->post(route('club.shifts.closures.store'), ['date' => '2026-12-18', 'reason' => 'مرة ثانية'])->assertSessionHasErrors('date');

        $closure = $this->asTenant($club, fn () => ShiftClosure::sole());
        $this->actingAs($owner)->delete(route('club.shifts.closures.destroy', $closure))->assertSessionHasNoErrors();
        $this->assertSame('upcoming', $state());
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'shifts.closed']);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'shifts.reopened']);
    }

    public function test_the_employee_is_notified_when_her_day_changes(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$user, $amira] = $this->receptionist($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');

        $this->actingAs($this->owner($club))->patch(route('club.shifts.days.update', $day), ['status' => 'leave', 'note' => 'إجازة'])->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($user) {
            $note = StaffNotification::sole(); // her bell only: notifyUser reaches no one else, not even the owner
            $this->assertSame($user->id, $note->user_id);
            $this->assertSame('shift', $note->kind);
            $this->assertStringContainsString('ظهر', $note->text);
        });
    }

    public function test_without_staff_shifts_manage_every_change_is_forbidden(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $reception = $this->staff($club, 'reception');
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');
        $day = $this->day($club, $shift, $this->employee($club, 'أميرة'), '2026-12-10');

        $this->actingAs($reception)->post(route('club.shifts.definitions.store'), ['name' => 'س', 'kind' => 'work', 'starts_at' => '08:00', 'ends_at' => '09:00'])->assertForbidden();
        $this->actingAs($reception)->put(route('club.shifts.pattern'), ['shift_id' => $shift->id, 'weekday' => 4, 'employee_ids' => [], 'from' => '2026-12-10'])->assertForbidden();
        $this->actingAs($reception)->patch(route('club.shifts.days.update', $day), ['status' => 'leave'])->assertForbidden();
        $this->actingAs($reception)->post(route('club.shifts.days.swap'), ['a' => $day->id, 'b' => $day->id])->assertForbidden();
        $this->actingAs($reception)->post(route('club.shifts.closures.store'), ['date' => '2026-12-18', 'reason' => 'س'])->assertForbidden();
    }

    public function test_ids_from_another_club_are_refused(): void
    {
        $this->at('2026-12-09 10:00');
        $other = $this->club('B');
        $stranger = $this->employee($other, 'سعاد');
        $club = $this->club();
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');

        $this->actingAs($this->owner($club))->post(route('club.shifts.days.assign'), ['shift_id' => $shift->id, 'date' => '2026-12-10', 'employee_id' => $stranger->id])
            ->assertSessionHasErrors('employee_id');
    }
}
