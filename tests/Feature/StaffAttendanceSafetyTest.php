<?php

namespace Tests\Feature;

use App\Core\Backup\TenantTables;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DevicePunch;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Attendance by employee file (2026-12-08) around its edges: a backup restores in an order the new links allow; an
 * account linked to a file later brings its attendance with it; the device page's simulation knows staff by file; and
 * going back leaves no staff number that the old code would read as a member's.
 */
class StaffAttendanceSafetyTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_a_restore_inserts_every_table_after_the_tables_it_points_at(): void
    {
        $order = array_flip(TenantTables::ORDER);
        $links = DB::select("select tc.table_name as child, ccu.table_name as parent
            from information_schema.table_constraints tc
            join information_schema.constraint_column_usage ccu on ccu.constraint_name = tc.constraint_name and ccu.table_schema = tc.table_schema
            where tc.constraint_type = 'FOREIGN KEY' and tc.table_schema = current_schema()");

        $wrong = [];
        foreach ($links as $link) {
            if ($link->child !== $link->parent && isset($order[$link->child], $order[$link->parent]) && $order[$link->parent] > $order[$link->child]) {
                $wrong[] = "{$link->child} → {$link->parent}";
            }
        }

        $this->assertSame([], array_values(array_unique($wrong)), 'a restore inserts a row before the row it points at');
    }

    public function test_attendance_of_an_account_linked_to_a_file_later_comes_with_it(): void
    {
        $club = $this->club();
        $account = $this->staff($club, 'reception', ['name' => 'منى']);
        $this->travelTo(now()->startOfDay()->setTime(9, 0));
        $this->actingAs($account)->post(route('club.staff-attendance.punch'))->assertSessionHas('success', 'تم تسجيل الحضور.');

        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'منى', 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->assertSame($file->id, $this->asTenant($club, fn () => StaffAttendance::sole()->employee_id));

        // The same open day closes, rather than a second one opening.
        $this->travel(8)->hours();
        $this->actingAs($account)->post(route('club.staff-attendance.punch'))->assertSessionHas('success', 'تم تسجيل الانصراف.');
        $this->assertSame(1, $this->asTenant($club, fn () => StaffAttendance::count()));

        // Linking an existing file to an account later does the same.
        $other = $this->staff($club, 'reception', ['name' => 'ريم']);
        $this->actingAs($other)->post(route('club.staff-attendance.punch'));
        $later = $this->asTenant($club, fn () => Employee::create(['name' => 'ريم', 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->asTenant($club, fn () => $later->forceFill(['user_id' => $other->id])->save());
        $this->assertSame($later->id, $this->asTenant($club, fn () => StaffAttendance::where('user_id', $other->id)->sole()->employee_id));
    }

    public function test_the_device_simulation_knows_a_staff_member_by_her_file(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $device = $this->asTenant($club, function () {
            $device = new AccessDevice(['name' => 'Main gate', 'type' => 'turnstile', 'purpose' => 'both', 'direction' => 'in']);
            $device->issueToken();
            $device->save();

            return $device;
        });
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'سعاد', 'basic_salary' => '200.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'employee', 'holder_id' => $file->id, 'type' => 'fingerprint', 'identifier' => '800009']));

        $this->actingAs($owner)->post(route('club.devices.simulate', $device), ['credential_type' => 'fingerprint', 'credential' => '800009'])
            ->assertSessionHas('device_simulation', fn ($r) => $r['allowed'] === true && $r['holder'] === 'سعاد');
    }

    public function test_going_back_leaves_no_staff_number_the_old_code_would_read_as_a_member(): void
    {
        $club = $this->club();
        $account = $this->staff($club, 'reception', ['name' => 'منى']);
        [$withAccount, $without] = $this->asTenant($club, fn () => [
            Employee::create(['name' => 'منى', 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']),
            Employee::create(['name' => 'سعاد', 'basic_salary' => '200.000', 'status' => 'active', 'payment_method' => 'cash']),
        ]);
        $this->asTenant($club, function () use ($withAccount, $without) {
            AccessCredential::create(['holder_type' => 'employee', 'holder_id' => $withAccount->id, 'type' => 'fingerprint', 'identifier' => '800001']);
            AccessCredential::create(['holder_type' => 'employee', 'holder_id' => $without->id, 'type' => 'fingerprint', 'identifier' => '800002']);
        });

        $migration = require base_path('app/Modules/Gym/Database/migrations/2026_12_08_000100_staff_attendance_by_employee.php');
        $migration->withdrawEmployeeHolders();

        $this->asTenant($club, function () use ($account) {
            $this->assertSame([['user', $account->id, '800001']], AccessCredential::get()->map(fn ($c) => [$c->holder_type, (int) $c->holder_id, $c->identifier])->all());
            $this->assertSame(0, DevicePunch::where('holder_type', 'employee')->count());
        });
    }
}
