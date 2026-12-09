<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\ShiftRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsShifts;
use Tests\TestCase;

/** The management pages of the staff shifts (2026-12-09): today, the roster, the requests — staff_shifts.view. */
class ShiftPagesTest extends TestCase
{
    use BuildsClubs, BuildsShifts, RefreshDatabase;

    public function test_today_shows_each_shift_with_people_states_and_the_gap(): void
    {
        $this->at('2026-12-10 14:00');
        $club = $this->club();
        $ruqaya = $this->employee($club, 'رقية');
        $amira = $this->employee($club, 'أميرة');
        $morning = $this->shift($club, 'صباحي', '08:00', '12:30');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $evening = $this->shift($club, 'مسائي', '16:00', '20:00');
        $this->onRoster($club, $evening, $this->employee($club, 'أميمة', null, 'on_leave'), [4]);
        $this->day($club, $morning, $ruqaya, '2026-12-10');
        $this->day($club, $noon, $amira, '2026-12-10');
        $this->punch($club, $ruqaya, '2026-12-10 07:58', '2026-12-10 12:31');
        $this->punch($club, $amira, '2026-12-10 13:12');

        $this->actingAs($this->owner($club))->get(route('club.shifts.today'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Gym/Shifts/Today')
                ->where('date', '2026-12-10')
                ->has('shifts', 3)
                ->where('shifts.0.name', 'صباحي')
                ->where('shifts.0.people.0.state', 'done')
                ->where('shifts.1.people.0.employee', 'أميرة')
                ->where('shifts.1.people.0.state', 'on_shift')
                ->where('shifts.1.people.0.late', 12)
                ->where('shifts.2.uncovered', true)
                ->where('gaps', [['from' => '12:30', 'to' => '13:00']])
                ->where('can.manage', true));
    }

    public function test_roster_week_and_month_props(): void
    {
        $this->at('2026-12-10 10:00');
        $club = $this->club();
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $amira = $this->employee($club, 'أميرة');
        $this->onRoster($club, $noon, $amira, [4]);
        $this->day($club, $noon, $amira, '2026-12-10');

        $this->actingAs($this->owner($club))->get(route('club.shifts.roster', ['date' => '2026-12-10']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Gym/Shifts/Roster')
                ->where('view', 'week')
                ->where('from', '2026-12-05') // the club week starts on Saturday
                ->where('to', '2026-12-11')
                ->has('dates', 7)
                ->where('cells.2026-12-10|'.$noon->id.'.0.employee', 'أميرة')
                ->where('pattern.'.$noon->id.'|4', [$amira->id])
                ->has('employees', 1));

        $this->actingAs($this->owner($club))->get(route('club.shifts.roster', ['date' => '2026-12-10', 'view' => 'month']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('view', 'month')->where('from', '2026-12-01')->has('dates', 31));
    }

    public function test_requests_page_lists_pending_first_with_who_may_decide(): void
    {
        $this->at('2026-12-10 10:00');
        $club = $this->club();
        [$user, $amira] = $this->receptionist($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-11');
        $this->actingAs($user)->post(route('club.my-shifts.requests.store'), ['type' => 'emergency', 'shift_day_id' => $day->id, 'change' => ['kind' => 'absent'], 'reason' => 'موعد طبي']);

        $this->actingAs($this->owner($club))->get(route('club.shifts.requests'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Gym/Shifts/Requests')
                ->has('pending', 1)
                ->where('pending.0.employee', 'أميرة')
                ->where('pending.0.status', ShiftRequest::PENDING)
                ->where('pending.0.can_decide', true)
                ->where('pending.0.summary', fn ($s) => str_contains($s, 'لن تحضر')));
    }

    public function test_reception_gets_403_on_all_three(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->get(route('club.shifts.today'))->assertForbidden();
        $this->actingAs($reception)->get(route('club.shifts.roster'))->assertForbidden();
        $this->actingAs($reception)->get(route('club.shifts.requests'))->assertForbidden();
    }
}
