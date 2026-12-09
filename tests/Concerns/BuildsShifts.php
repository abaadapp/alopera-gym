<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftPattern;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;

/** Shifts, employee files, roster lines, days and punches for the staff-shift tests (2026-12-09). Uses BuildsClubs. */
trait BuildsShifts
{
    protected function shift(Tenant $club, string $name, string $from, string $to, array $attributes = []): Shift
    {
        return $this->asTenant($club, fn () => Shift::create(['name' => $name, 'starts_at' => $from, 'ends_at' => $to] + $attributes));
    }

    protected function employee(Tenant $club, string $name, ?User $account = null, string $status = 'active'): Employee
    {
        return $this->asTenant($club, fn () => Employee::create(['name' => $name, 'basic_salary' => '200.000', 'payment_method' => 'cash', 'status' => $status, 'user_id' => $account?->id]));
    }

    /** A reception account with its own employee file. */
    protected function receptionist(Tenant $club, string $name): array
    {
        $user = $this->staff($club, 'reception', ['name' => $name]);

        return [$user, $this->employee($club, $name, $user)];
    }

    /** A roster line in force from a date (default: long ago) on the given weekdays. */
    protected function onRoster(Tenant $club, Shift $shift, Employee $employee, array $weekdays, string $from = '2026-01-01', ?string $to = null): void
    {
        $this->asTenant($club, function () use ($shift, $employee, $weekdays, $from, $to) {
            foreach ($weekdays as $weekday) {
                ShiftPattern::create(['shift_id' => $shift->id, 'employee_id' => $employee->id, 'weekday' => $weekday, 'effective_from' => $from, 'effective_to' => $to]);
            }
        });
    }

    protected function day(Tenant $club, Shift $shift, Employee $employee, string $date, array $attributes = []): ShiftDay
    {
        return $this->asTenant($club, fn () => ShiftDay::create(['date' => $date, 'shift_id' => $shift->id, 'employee_id' => $employee->id, 'starts_at' => $shift->starts_at, 'ends_at' => $shift->ends_at] + $attributes));
    }

    /** A punch pair in the club's zone: «2026-12-10 13:12» → «2026-12-10 15:50» (null: still in). */
    protected function punch(Tenant $club, Employee $employee, string $in, ?string $out = null): StaffAttendance
    {
        return $this->asTenant($club, fn () => StaffAttendance::create([
            'employee_id' => $employee->id, 'user_id' => $employee->user_id, 'method' => 'fingerprint',
            'clock_in_at' => CarbonImmutable::parse($in, 'Asia/Muscat'), 'clock_out_at' => $out ? CarbonImmutable::parse($out, 'Asia/Muscat') : null,
        ]));
    }

    /** Freeze the clock at a wall time in Muscat. */
    protected function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Muscat'));
    }
}
