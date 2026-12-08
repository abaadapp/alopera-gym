<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Access\AccessControlService;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Who reads attendance by employee file (owner's decision, 2026-12-08): her file, the payroll, the staff attendance page
 * and its report — for a staff member with no sign-in account as for one with an account.
 */
class StaffAttendanceReadersTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function fileWithoutAccount(Tenant $club, string $name = 'سعاد'): Employee
    {
        return $this->asTenant($club, fn () => Employee::create(['name' => $name, 'basic_salary' => '200.000', 'status' => 'active', 'payment_method' => 'cash']));
    }

    /** One worked day of 8 hours, punched on her file. */
    private function workedDay(Tenant $club, Employee $file): void
    {
        $this->asTenant($club, function () use ($file) {
            $access = app(AccessControlService::class);
            $access->staffPunch($file, null, 'fingerprint', now()->startOfMonth()->setTime(8, 0));
            $access->staffPunch($file, null, 'fingerprint', now()->startOfMonth()->setTime(16, 0));
        });
    }

    public function test_her_file_shows_her_attendance_without_an_account(): void
    {
        $club = $this->club();
        $file = $this->fileWithoutAccount($club);
        $this->workedDay($club, $file);

        $this->actingAs($this->owner($club))->get(route('club.employees.show', $file))
            ->assertInertia(fn (AssertableInertia $p) => $p->has('attendance', 1)->where('attendance.0.hours', 8)->where('stats.days', 1));
    }

    public function test_a_manual_entry_is_recorded_on_a_file_without_an_account(): void
    {
        $club = $this->club();
        $file = $this->fileWithoutAccount($club);

        $this->actingAs($this->owner($club))->post(route('club.employees.attendance', $file), [
            'date' => now()->subDay()->toDateString(), 'in' => '09:00', 'out' => '15:00', 'notes' => 'نسيت البصمة',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'سُجّل الحضور.');

        $this->asTenant($club, function () use ($file) {
            $row = StaffAttendance::sole();
            $this->assertSame([$file->id, null, 'correction'], [$row->employee_id, $row->user_id, $row->method]);
        });
    }

    public function test_the_payroll_counts_the_days_and_hours_of_someone_without_an_account(): void
    {
        $club = $this->club();
        $file = $this->fileWithoutAccount($club);
        $this->workedDay($club, $file);

        $this->actingAs($this->owner($club))->post(route('club.payroll.store'), ['month' => now()->format('Y-m')])->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($file) {
            $item = PayrollRun::firstOrFail()->items()->where('employee_id', $file->id)->sole();
            $this->assertSame(1, (int) $item->attendance_days);
            $this->assertEquals(8, (float) $item->attendance_hours);
        });
    }

    public function test_the_attendance_page_names_and_filters_by_employee_file(): void
    {
        $club = $this->club();
        $suad = $this->fileWithoutAccount($club, 'سعاد');
        $noor = $this->fileWithoutAccount($club, 'نور');
        $this->workedDay($club, $suad);
        $this->workedDay($club, $noor);
        $owner = $this->owner($club);

        $this->actingAs($owner)->get(route('club.staff-attendance.index', ['employee_id' => $noor->id]))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('filters.employee_id', $noor->id)->has('rows.data', 1)->where('rows.data.0.user', 'نور')
                ->where('staff', fn ($staff) => collect($staff)->pluck('name')->contains('سعاد')));
    }

    public function test_the_staff_attendance_report_counts_each_file(): void
    {
        $club = $this->club();
        $suad = $this->fileWithoutAccount($club, 'سعاد');
        $this->workedDay($club, $suad);

        $this->actingAs($this->owner($club))->get(route('club.reports.show', ['report' => 'staff-attendance', 'employee_id' => $suad->id, 'range' => 'custom', 'from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()]))
            ->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('data.summary.0.user', 'سعاد')->where('data.summary.0.hours', 8)->where('data.options.employee_id', $suad->id));
    }
}
