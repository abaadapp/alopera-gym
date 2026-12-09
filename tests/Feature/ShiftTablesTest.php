<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** The shift tables (2026-12-09): scoped to their club, a shift ends after it starts, one row per day, shift and employee. */
class ShiftTablesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_shift_rows_are_scoped_to_their_club(): void
    {
        $a = $this->club('A');
        $b = $this->club('B');
        $this->asTenant($a, fn () => Shift::create(['name' => 'صباحي', 'starts_at' => '08:00', 'ends_at' => '12:30']));

        $this->assertSame(1, $this->asTenant($a, fn () => Shift::count()));
        $this->assertSame(0, $this->asTenant($b, fn () => Shift::count()));
    }

    public function test_a_shift_cannot_end_before_it_starts(): void
    {
        $club = $this->club();

        $this->expectException(QueryException::class);
        $this->asTenant($club, fn () => Shift::create(['name' => 'خطأ', 'starts_at' => '12:00', 'ends_at' => '08:00']));
    }

    public function test_one_row_per_day_shift_and_employee(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            $shift = Shift::create(['name' => 'صباحي', 'starts_at' => '08:00', 'ends_at' => '12:30']);
            $employee = Employee::create(['name' => 'رقية', 'basic_salary' => '200.000', 'payment_method' => 'cash']);
            $row = ['date' => '2026-12-10', 'shift_id' => $shift->id, 'employee_id' => $employee->id, 'starts_at' => '08:00', 'ends_at' => '12:30'];
            ShiftDay::create($row);

            $this->expectException(UniqueConstraintViolationException::class);
            ShiftDay::create($row);
        });
    }

    public function test_a_day_reads_its_planned_times_in_the_club_zone(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            $shift = Shift::create(['name' => 'ظهر', 'starts_at' => '13:00', 'ends_at' => '16:00']);
            $employee = Employee::create(['name' => 'أميرة', 'basic_salary' => '200.000', 'payment_method' => 'cash']);
            $day = ShiftDay::create(['date' => '2026-12-10', 'shift_id' => $shift->id, 'employee_id' => $employee->id, 'starts_at' => '13:00', 'ends_at' => '16:00']);

            $this->assertSame('2026-12-10 13:00', $day->fresh()->plannedStart()->format('Y-m-d H:i'));
            $this->assertSame('2026-12-10 16:00', $day->fresh()->plannedEnd()->format('Y-m-d H:i'));
            $this->assertSame(ShiftDay::WORK, $day->fresh()->status);
            $this->assertSame(ShiftDay::PATTERN, $day->fresh()->source);
        });
    }

    public function test_the_grace_settings_save_and_default_to_zero(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $this->actingAs($owner)->get(route('club.settings.payroll'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('settings.late_grace_minutes', 0)->where('settings.early_leave_grace_minutes', 0));

        $this->actingAs($owner)->put(route('club.settings.payroll.update'), ['punch_window_seconds' => 60, 'late_grace_minutes' => 10, 'early_leave_grace_minutes' => 5])
            ->assertSessionHasNoErrors();

        $settings = $club->fresh()->settings['payroll'];
        $this->assertSame(10, $settings['late_grace_minutes']);
        $this->assertSame(5, $settings['early_leave_grace_minutes']);
    }
}
