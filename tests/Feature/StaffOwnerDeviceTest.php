<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Owners and users in the staff section: added as «مالك» (the owner's role, by an owner only) or «مستخدم» (a role
 * chosen), a salary optional; then put on the gate device from their file by their sign-in account, face and finger,
 * as members are — and their reads become their attendance.
 */
class StaffOwnerDeviceTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const SN = 'AJE1260501144';

    private function pushDevice(Tenant $club, string $purpose = 'both'): AccessDevice
    {
        return $this->asTenant($club, function () use ($purpose) {
            $device = new AccessDevice(['name' => 'جهاز البوابة', 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'serial_number' => self::SN, 'purpose' => $purpose, 'direction' => 'in']);
            $device->issueToken();
            $device->save();

            return $device;
        });
    }

    private function device(string $method, string $uri, string $body = ''): TestResponse
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $this->call($method, 'https://'.$host.$uri, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '212.146.165.23'], $body);
    }

    private function role(Tenant $club, string $key): int
    {
        return (int) $this->asTenant($club, fn () => Role::where('key', $key)->value('id'));
    }

    private function add(Tenant $club, User $by, array $fields): Employee
    {
        $this->actingAs($by)->post(route('club.employees.store'), $fields + ['status' => 'active', 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        return $this->asTenant($club, fn () => Employee::where('name', $fields['name'])->firstOrFail());
    }

    public function test_an_owner_and_a_user_are_added_without_a_salary(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $partner = $this->add($club, $owner, ['name' => 'شريك', 'account_mode' => 'new', 'account_email' => 'partner@club.test', 'account_role_id' => $this->role($club, 'owner')]);
        $desk = $this->add($club, $owner, ['name' => 'هند', 'basic_salary' => '', 'account_mode' => 'new', 'account_email' => 'hind@club.test', 'account_role_id' => $this->role($club, 'reception')]);

        $this->assertSame('0.000', $partner->basic_salary);
        $this->assertSame('0.000', $desk->basic_salary);
        $this->assertTrue(User::findOrFail($partner->user_id)->isOwner());
        $this->assertSame($this->role($club, 'reception'), User::findOrFail($desk->user_id)->role_id);
    }

    public function test_only_an_owner_adds_an_owner(): void
    {
        $club = $this->club();
        $manager = $this->staff($club, 'manager');

        $this->actingAs($manager)->post(route('club.employees.store'), [
            'name' => 'دخيل', 'status' => 'active', 'payment_method' => 'cash',
            'account_mode' => 'new', 'account_email' => 'x@club.test', 'account_role_id' => $this->role($club, 'owner'),
        ]);

        $this->assertNull(User::where('email', 'x@club.test')->first());
    }

    public function test_an_owner_is_put_on_the_gate_by_their_account_and_their_reads_are_attendance(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 09:00:00', 'Asia/Muscat'));
        $club = $this->club();
        $club->forceFill(['timezone' => 'Asia/Muscat'])->save();
        $owner = $this->owner($club);
        $device = $this->pushDevice($club);
        $partner = $this->add($club, $owner, ['name' => 'شريك', 'account_mode' => 'new', 'account_email' => 'partner@club.test', 'account_role_id' => $this->role($club, 'owner')]);
        $pin = (string) (900000 + $partner->user_id);

        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $partner))
            ->assertOk()->assertJson(['has_account' => true, 'pin' => $pin, 'on_device' => false, 'devices' => [['id' => $device->id]]]);
        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $partner), ['device_id' => $device->id])->assertOk();

        // Add, face, finger — one at a time, the staff member's name on the device.
        foreach (['DATA UPDATE USERINFO', 'ENROLL_BIO', 'ENROLL_FP'] as $expected) {
            $line = (string) $this->device('GET', '/iclock/getrequest?SN='.self::SN)->getContent();
            $this->assertStringContainsString($expected, $line);
            $this->assertStringContainsString('PIN='.$pin, $line);
            if ($expected === 'DATA UPDATE USERINFO') {
                $this->assertStringContainsString('Name=شريك', $line);
            }
            $this->device('POST', '/iclock/devicecmd?SN='.self::SN, 'ID='.explode(':', $line)[1]."&Return=0&CMD=DATA\n")->assertOk();
        }

        $this->asTenant($club, function () use ($partner, $pin) {
            $this->assertSame(3, DeviceCommand::where('user_id', $partner->user_id)->where('status', DeviceCommand::DONE)->count());
            $this->assertTrue(AccessCredential::where(['holder_type' => 'user', 'holder_id' => $partner->user_id, 'type' => 'fingerprint', 'identifier' => $pin])->exists());
        });
        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $partner))->assertJson(['on_device' => true]);

        // Her face at the gate: her attendance.
        $this->travel(1)->hours();
        $this->device('POST', '/iclock/cdata?SN='.self::SN.'&table=ATTLOG', $pin."\t2026-12-05 09:30:00\t0\t15\t0\n")->assertContent('OK: 1');
        $this->asTenant($club, fn () => $this->assertSame($partner->user_id, StaffAttendance::sole()->user_id));
    }

    public function test_a_members_only_gate_says_so_and_takes_no_staff(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $device = $this->pushDevice($club, 'members');
        $desk = $this->add($club, $owner, ['name' => 'هند', 'account_mode' => 'new', 'account_email' => 'hind@club.test', 'account_role_id' => $this->role($club, 'reception')]);

        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $desk))->assertJson(['devices' => [], 'members_only' => true]);
        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $desk), ['device_id' => $device->id])->assertStatus(422);
        $this->asTenant($club, fn () => $this->assertSame(0, DeviceCommand::count()));
    }

    public function test_without_an_account_there_is_nothing_to_put_on_the_device(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $device = $this->pushDevice($club);
        $cleaner = $this->add($club, $owner, ['name' => 'عامل', 'basic_salary' => '150']);

        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $cleaner))->assertJson(['has_account' => false]);
        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $cleaner), ['device_id' => $device->id])->assertStatus(422);
        $this->actingAs($this->staff($club, 'reception'))->postJson(route('club.employees.device-enrollment.store', $cleaner), ['device_id' => $device->id])->assertForbidden();
    }

    public function test_a_failed_add_cancels_only_that_persons_face_and_finger(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $device = $this->pushDevice($club);
        $a = $this->add($club, $owner, ['name' => 'أ', 'account_mode' => 'new', 'account_email' => 'a@club.test', 'account_role_id' => $this->role($club, 'reception')]);
        $b = $this->add($club, $owner, ['name' => 'ب', 'account_mode' => 'new', 'account_email' => 'b@club.test', 'account_role_id' => $this->role($club, 'reception')]);
        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $a), ['device_id' => $device->id])->assertOk();
        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $b), ['device_id' => $device->id])->assertOk();
        $this->actingAs($owner)->post(route('club.devices.command', $device), ['kind' => 'refresh']);

        $line = (string) $this->device('GET', '/iclock/getrequest?SN='.self::SN)->getContent();
        $this->device('POST', '/iclock/devicecmd?SN='.self::SN, 'ID='.explode(':', $line)[1]."&Return=-1&CMD=DATA\n")->assertOk();

        $this->asTenant($club, function () use ($a, $b) {
            $this->assertSame([DeviceCommand::FAILED, DeviceCommand::CANCELLED, DeviceCommand::CANCELLED], DeviceCommand::where('user_id', $a->user_id)->orderBy('id')->pluck('status')->all());
            $this->assertSame([DeviceCommand::QUEUED], DeviceCommand::where('user_id', $b->user_id)->distinct()->pluck('status')->all());
            $this->assertSame(DeviceCommand::QUEUED, DeviceCommand::where('kind', 'refresh')->value('status'));
        });
    }
}
