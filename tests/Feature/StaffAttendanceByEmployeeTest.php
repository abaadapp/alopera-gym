<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DevicePunch;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Attendance is the employee file's (owner's decision, 2026-12-08): every punch — the door device, a reader, the panel —
 * lands on the file, with or without a sign-in account. An account with no file keeps punching on the account.
 */
class StaffAttendanceByEmployeeTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const SN = 'AJE1260501144';

    private function pushDevice(Tenant $club): AccessDevice
    {
        return $this->asTenant($club, function () {
            $device = new AccessDevice(['name' => 'جهاز البوابة', 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'serial_number' => self::SN, 'purpose' => 'both', 'direction' => 'in']);
            $device->issueToken();
            $device->save();

            return $device;
        });
    }

    /** @param  int  $verify  how the device read her: 1 a finger (ZKTeco), 15 a face */
    private function attlog(string $pin, string $at, int $verify = 1): TestResponse
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $this->call('POST', 'https://'.$host.'/iclock/cdata?SN='.self::SN.'&table=ATTLOG&Stamp=9999', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '212.146.165.23'], "{$pin}\t{$at}\t0\t{$verify}\t0\t0\t0\n");
    }

    private function fileWithoutAccount(Tenant $club, string $name = 'سعاد', string $status = 'active'): Employee
    {
        return $this->asTenant($club, fn () => Employee::create(['name' => $name, 'basic_salary' => '200.000', 'status' => $status, 'payment_method' => 'cash']));
    }

    private function onDevice(Tenant $club, Employee $employee, string $pin): void
    {
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'employee', 'holder_id' => $employee->id, 'type' => 'fingerprint', 'identifier' => $pin, 'label' => 'جهاز البصمة']));
    }

    public function test_an_employee_without_an_account_clocks_in_and_out_on_the_door_device(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $file = $this->fileWithoutAccount($club);
        $this->onDevice($club, $file, '800001');
        $this->travel(2)->hours();

        $this->attlog('800001', now()->subMinutes(100)->format('Y-m-d H:i:s'))->assertOk();
        $this->attlog('800001', now()->subMinutes(10)->format('Y-m-d H:i:s'))->assertOk();

        $this->asTenant($club, function () use ($file, $device) {
            $row = StaffAttendance::sole();
            $this->assertSame($file->id, $row->employee_id);
            $this->assertNull($row->user_id);
            $this->assertSame($device->id, $row->access_device_id);
            $this->assertNotNull($row->clock_out_at);
            $this->assertSame('سعاد', $row->personName());
            $this->assertSame(['employee', $file->id], [DevicePunch::first()->holder_type, (int) DevicePunch::first()->holder_id]);
        });
    }

    /**
     * The owner's decision (2026-12-10): on the door device a staff member's finger is her attendance; her face (or a
     * card, a code) only lets her through the door, any number of times a day, and never opens or closes her day.
     */
    public function test_only_her_finger_is_attendance_her_face_only_opens_the_door(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        $file = $this->fileWithoutAccount($club);
        $this->onDevice($club, $file, '800001');
        $this->travel(3)->hours();

        $this->attlog('800001', now()->subMinutes(170)->format('Y-m-d H:i:s'), 15)->assertOk();
        $this->attlog('800001', now()->subMinutes(160)->format('Y-m-d H:i:s'))->assertOk();
        $this->attlog('800001', now()->subMinutes(90)->format('Y-m-d H:i:s'), 15)->assertOk();
        $this->attlog('800001', now()->subMinutes(80)->format('Y-m-d H:i:s'), 15)->assertOk();
        $this->attlog('800001', now()->subMinutes(70)->format('Y-m-d H:i:s'), 2)->assertOk();

        $this->asTenant($club, function () use ($file) {
            // One day opened by her finger, still open: the faces and the card in between did not close it.
            $row = StaffAttendance::sole();
            $this->assertSame($file->id, $row->employee_id);
            $this->assertNull($row->clock_out_at);
            $punches = DevicePunch::orderBy('punched_at')->get();
            $this->assertSame(['staff_door', 'staff', 'staff_door', 'staff_door', 'staff_door'], $punches->pluck('outcome')->all());
            // Each door pass is still hers, in the device's log.
            $this->assertSame([$file->id], $punches->pluck('holder_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
            $this->assertNull($punches->first()->staff_attendance_id);
        });

        // Her finger again closes the day.
        $this->attlog('800001', now()->subMinutes(5)->format('Y-m-d H:i:s'))->assertOk();
        $this->asTenant($club, fn () => $this->assertNotNull(StaffAttendance::sole()->clock_out_at));
    }

    public function test_the_panel_and_the_device_land_on_the_same_open_day_for_someone_with_an_account(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        $account = $this->staff($club, 'reception', ['name' => 'منى']);
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'منى ع', 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->onDevice($club, $file, '800002');
        $this->travel(1)->hours();

        $this->actingAs($account)->post(route('club.staff-attendance.punch'))->assertSessionHas('success', 'تم تسجيل الحضور.');
        $this->travel(4)->hours();
        $this->attlog('800002', now()->format('Y-m-d H:i:s'))->assertOk();

        $this->asTenant($club, function () use ($file, $account) {
            $row = StaffAttendance::sole();
            $this->assertSame([$file->id, $account->id], [$row->employee_id, $row->user_id]);
            $this->assertNotNull($row->clock_out_at);
            $this->assertSame('منى ع', $row->personName());
        });
    }

    public function test_a_number_linked_to_the_account_still_counts_for_her_file(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $account = $this->staff($club, 'reception', ['name' => 'ريم']);
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'ريم', 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'user', 'holder_id' => $account->id, 'type' => 'fingerprint', 'identifier' => '555']));

        $this->travel(1)->hours();
        $this->attlog('555', now()->subMinutes(5)->format('Y-m-d H:i:s'))->assertOk();

        $this->assertSame($file->id, $this->asTenant($club, fn () => StaffAttendance::sole()->employee_id));
    }

    public function test_a_punch_after_the_end_of_service_is_not_attendance(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        $file = $this->fileWithoutAccount($club, 'هند', 'terminated');
        $this->onDevice($club, $file, '800003');

        $this->travel(1)->hours();
        $this->attlog('800003', now()->subMinutes(5)->format('Y-m-d H:i:s'))->assertOk();

        $this->asTenant($club, function () {
            $this->assertSame(0, StaffAttendance::count());
            $this->assertSame('unlinked', DevicePunch::sole()->outcome);
        });
    }

    public function test_an_account_without_a_file_still_punches_from_the_panel(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.staff-attendance.punch'))->assertSessionHas('success', 'تم تسجيل الحضور.');

        $this->asTenant($club, function () use ($owner) {
            $row = StaffAttendance::sole();
            $this->assertSame([null, $owner->id], [$row->employee_id, $row->user_id]);
            $this->assertSame($owner->name, $row->personName());
        });
    }

    public function test_a_reader_punch_through_the_api_lands_on_the_file(): void
    {
        $club = $this->club();
        $file = $this->fileWithoutAccount($club, 'نوال');
        $token = $this->asTenant($club, function () {
            $device = new AccessDevice(['name' => 'قارئ', 'type' => 'turnstile', 'purpose' => 'staff', 'direction' => 'in']);
            $token = $device->issueToken();
            $device->save();

            return $token;
        });
        $this->onDevice($club, $file, '800004');

        $this->withToken($token)->postJson(route('devices.staff-punch'), ['credential_type' => 'fingerprint', 'credential' => '800004'])
            ->assertOk()->assertJsonPath('type', 'in')->assertJsonPath('name', 'نوال');

        $this->assertSame($file->id, $this->asTenant($club, fn () => StaffAttendance::sole()->employee_id));
    }

    public function test_old_attendance_by_account_is_given_its_file(): void
    {
        $club = $this->club();
        $account = $this->staff($club, 'reception', ['name' => 'لمى']);
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'لمى', 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $row = $this->asTenant($club, fn () => StaffAttendance::create(['user_id' => $account->id, 'clock_in_at' => now()->subDay(), 'method' => 'manual']));
        DB::table('gym_staff_attendances')->where('id', $row->id)->update(['employee_id' => null]);

        $migration = require base_path('app/Modules/Gym/Database/migrations/2026_12_08_000100_staff_attendance_by_employee.php');
        $migration->backfill();

        $this->assertSame($file->id, (int) DB::table('gym_staff_attendances')->where('id', $row->id)->value('employee_id'));
    }
}
