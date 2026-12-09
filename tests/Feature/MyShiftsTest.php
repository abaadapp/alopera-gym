<?php

namespace Tests\Feature;

use App\Modules\Gym\Services\Shifts\ShiftSummary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsShifts;
use Tests\TestCase;

/** «دوامي» (2026-12-09): her own days, numbers and requests; colleagues only by name. */
class MyShiftsTest extends TestCase
{
    use BuildsClubs, BuildsShifts, RefreshDatabase;

    public function test_my_shifts_shows_only_her_numbers_and_colleague_names_without_states(): void
    {
        $this->at('2026-12-10 14:00');
        $club = $this->club();
        [$user, $amira] = $this->receptionist($club, 'أميرة');
        [, $omaima] = $this->receptionist($club, 'أميمة');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $evening = $this->shift($club, 'مسائي', '16:00', '20:00');
        $this->day($club, $noon, $amira, '2026-12-10');
        $this->day($club, $evening, $omaima, '2026-12-10', ['note' => 'موعد طبي']);
        $this->punch($club, $amira, '2026-12-10 13:12');

        $this->actingAs($user)->get(route('club.my-shifts'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Gym/Shifts/Mine')
                ->where('employee.name', 'أميرة')
                ->where('today.0.shift', 'ظهر')
                ->where('today.0.state', 'on_shift')
                ->where('today.0.late', 12)
                ->where('roster.2026-12-10', fn ($shifts) => collect($shifts)->firstWhere('name', 'مسائي')['people'] === ['أميمة'])
                ->where('roster.2026-12-10', fn ($shifts) => ! str_contains(json_encode($shifts), 'موعد طبي') && ! str_contains(json_encode($shifts), '"state"'))
                ->has('colleagues', 1)
                ->where('colleague_days.0.employee', 'أميمة')
                ->has('month'));
    }

    public function test_the_week_shows_each_shifts_own_times_not_a_colleagues_changed_ones(): void
    {
        $this->at('2026-12-10 09:00');
        $club = $this->club();
        [$user, $amira] = $this->receptionist($club, 'أميرة');
        $evening = $this->shift($club, 'مسائي', '16:00', '20:00');
        $this->day($club, $evening, $this->employee($club, 'أميمة'), '2026-12-10', ['starts_at' => '17:30', 'source' => 'request']);
        $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');

        $this->actingAs($user)->get(route('club.my-shifts'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('roster.2026-12-10', fn ($shifts) => collect($shifts)->firstWhere('name', 'مسائي')['starts_at'] === '16:00'));
    }

    public function test_without_an_employee_file_my_shifts_is_404(): void
    {
        $club = $this->club();

        $this->actingAs($this->staff($club, 'reception'))->get(route('club.my-shifts'))->assertNotFound();
    }

    public function test_the_month_summary_counts_late_absent_leave_and_hours(): void
    {
        $this->at('2026-12-12 22:00');
        $club = $this->club();
        $amira = $this->employee($club, 'أميرة');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $this->day($club, $noon, $amira, '2026-12-09');                       // on time
        $this->day($club, $noon, $amira, '2026-12-10');                       // late 12, left 10 early
        $this->day($club, $noon, $amira, '2026-12-11');                       // absent
        $this->day($club, $noon, $amira, '2026-12-12', ['status' => 'leave']); // leave
        $this->day($club, $noon, $amira, '2026-12-20');                       // not yet: not counted
        $this->punch($club, $amira, '2026-12-09 12:58', '2026-12-09 16:00');
        $this->punch($club, $amira, '2026-12-10 13:12', '2026-12-10 15:50');
        $this->punch($club, $amira, '2026-12-12 18:00', '2026-12-12 19:00'); // outside any shift

        $summary = $this->asTenant($club, fn () => app(ShiftSummary::class)->forEmployees(collect([$amira->id]), CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'))[$amira->id]);

        $this->assertSame(3, $summary['planned_days']);
        $this->assertSame(2, $summary['present_days']);
        $this->assertSame(1, $summary['absent_days']);
        $this->assertSame(1, $summary['leave_days']);
        $this->assertSame([1, 12, 1, 10], [$summary['late_count'], $summary['late_minutes'], $summary['early_count'], $summary['early_minutes']]);
        $this->assertSame(9.0, $summary['planned_hours']);
        $this->assertSame(6.67, $summary['worked_hours']); // 182 + 158 + 60 minutes
        $this->assertSame(1.03, $summary['outside_hours']); // 2 minutes before 13:00 on the 9th + the hour on the 12th
    }
}
