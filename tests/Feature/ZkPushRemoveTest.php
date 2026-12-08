<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\Member;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «حذف من الجهاز» (owner's decision, 2026-12-08): the person is deleted from every door device they are on, with their
 * face and finger. Once each device says done, the system forgets their number, so they can be enrolled again; their
 * past entries and attendance stay. Only a number the system gave is ever deleted.
 */
class ZkPushRemoveTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const SN = 'AJE1260501144';

    private function pushDevice(Tenant $club, string $serial = self::SN): AccessDevice
    {
        return $this->asTenant($club, function () use ($serial) {
            $device = new AccessDevice(['name' => 'جهاز '.$serial, 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'serial_number' => $serial, 'purpose' => 'both', 'direction' => 'in']);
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

    private function poll(string $serial = self::SN): string
    {
        return (string) $this->device('GET', '/iclock/getrequest?SN='.$serial)->assertOk()->getContent();
    }

    private function report(int $id, int $code = 0, string $serial = self::SN): void
    {
        $this->device('POST', '/iclock/devicecmd?SN='.$serial, "ID={$id}&Return={$code}&CMD=DATA\n")->assertOk();
    }

    private function idOf(string $line): int
    {
        $this->assertMatchesRegularExpression('/^C:\d+:/', $line);

        return (int) explode(':', $line)[1];
    }

    private function runAll(string $serial = self::SN): void
    {
        while (($line = $this->poll($serial)) !== 'OK' && str_starts_with($line, 'C:')) {
            $this->report($this->idOf($line), 0, $serial);
        }
    }

    private function memberOnDevice(Tenant $club, AccessDevice $device, User $by): Member
    {
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->actingAs($by)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        $this->runAll($device->serial_number);

        return $member->fresh();
    }

    private function pinOf(Member $member): string
    {
        return (string) (ZkPushCommands::PIN_BASE + (int) preg_replace('/\D/', '', $member->member_no));
    }

    public function test_a_member_is_deleted_from_the_device_and_then_the_system_forgets_their_number(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->memberOnDevice($club, $device, $owner);
        $pin = $this->pinOf($member);
        $this->actingAs($owner)->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])->assertOk();
        $this->runAll();

        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertOk()
            ->assertJsonPath('on_device', true)->assertJsonPath('removal.0.status', 'queued')->assertJsonPath('removal.0.label', 'حذف المشترك من الجهاز');

        $line = $this->poll();
        $this->assertSame("DATA DELETE USERINFO PIN={$pin}", explode(':', $line, 3)[2]);
        $this->report($this->idOf($line));
        $this->assertSame('OK', $this->poll());

        $this->actingAs($owner)->getJson(route('club.members.device-enrollment', $member))->assertOk()
            ->assertJsonPath('on_device', false)->assertJsonPath('suspended', false)
            ->assertJsonPath('steps', [])->assertJsonPath('access', [])->assertJsonPath('removal.0.status', 'done');
        $this->asTenant($club, function () use ($member) {
            $this->assertSame(0, AccessCredential::where('holder_type', 'member')->where('holder_id', $member->id)->count());
            $this->assertNull(Member::findOrFail($member->id)->device_suspended_at);
        });
    }

    public function test_after_a_removal_the_member_can_be_enrolled_again_with_the_same_number(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->memberOnDevice($club, $device, $owner);
        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertOk();
        $this->runAll();

        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk()
            ->assertJsonCount(3, 'steps')->assertJsonPath('steps.0.status', 'queued')->assertJsonPath('removal', []);
        $this->assertStringContainsString('PIN='.$this->pinOf($member), $this->poll());
    }

    public function test_what_was_still_waiting_for_the_person_is_not_sent(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->memberOnDevice($club, $device, $owner);
        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'both'])->assertOk();
        $this->actingAs($owner)->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])->assertOk();

        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertOk();

        $this->assertStringContainsString('DATA DELETE USERINFO', $this->poll());
        $this->asTenant($club, fn () => $this->assertSame(3, DeviceCommand::where('status', DeviceCommand::CANCELLED)->count()));
    }

    public function test_while_a_removal_is_waiting_nothing_else_is_queued_for_the_person(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->memberOnDevice($club, $device, $owner);
        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertOk();

        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertStatus(422);
        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'finger'])->assertStatus(422);
        $this->actingAs($owner)->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])->assertStatus(422);
        $this->asTenant($club, fn () => $this->assertSame(1, DeviceCommand::whereIn('status', DeviceCommand::OPEN)->count()));
    }

    public function test_a_number_linked_by_hand_is_never_deleted_from_here(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->member($club);
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'member', 'holder_id' => $member->id, 'type' => 'fingerprint', 'identifier' => '1']));

        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertStatus(422)
            ->assertJsonPath('message', 'رقم الجهاز 1 رُبط يدويًا من صفحة الأجهزة: احذفه من الجهاز نفسه.');
        $this->asTenant($club, fn () => $this->assertSame(0, DeviceCommand::count()));
        $this->assertSame('OK', $this->poll());
    }

    public function test_someone_not_on_the_device_cannot_be_removed_and_a_cashier_cannot_remove(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $this->actingAs($owner)->postJson(route('club.members.device-remove', $this->member($club)))->assertStatus(422);

        $member = $this->memberOnDevice($club, $device, $owner);
        $this->actingAs($this->staff($club, 'cashier'))->postJson(route('club.members.device-remove', $member))->assertForbidden();
        $this->asTenant($club, fn () => $this->assertSame(0, DeviceCommand::where('kind', 'remove')->count()));
    }

    public function test_when_one_device_fails_the_person_stays_on_the_device_until_it_is_pressed_again(): void
    {
        $club = $this->club();
        $first = $this->pushDevice($club);
        $second = $this->pushDevice($club, 'SECOND0000001');
        $owner = $this->owner($club);
        $member = $this->memberOnDevice($club, $first, $owner);
        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $second->id])->assertOk();
        $this->runAll('SECOND0000001');

        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertOk()->assertJsonCount(2, 'removal');
        $this->report($this->idOf($this->poll()));
        $this->report($this->idOf($this->poll('SECOND0000001')), -1004, 'SECOND0000001');

        $this->actingAs($owner)->getJson(route('club.members.device-enrollment', $member))
            ->assertJsonPath('on_device', true)->assertJsonPath('removal.0.status', 'done')->assertJsonPath('removal.1.status', 'failed');

        // Pressed again: the device that failed takes it, and then the number is forgotten.
        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertOk();
        $this->runAll();
        $this->runAll('SECOND0000001');
        $this->actingAs($owner)->getJson(route('club.members.device-enrollment', $member))->assertJsonPath('on_device', false);
    }

    /** @return array{0: User, 1: Employee} */
    private function staffOnDevice(Tenant $club, AccessDevice $device, bool $withAccount = true): array
    {
        $account = $withAccount ? $this->staff($club, 'reception', ['name' => 'منى']) : null;
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'منى', 'user_id' => $account?->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->asTenant($club, fn () => app(ZkPushCommands::class)->enrollStaff($device, $file, null));
        $this->runAll();

        return [$account, $file];
    }

    public function test_a_staff_member_without_an_account_is_deleted_from_the_device(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        [, $file] = $this->staffOnDevice($club, $device, false);

        $this->actingAs($owner)->postJson(route('club.employees.device-remove', $file))->assertOk()
            ->assertJsonPath('removal.0.label', 'حذف الموظف من الجهاز');
        $this->assertSame('DATA DELETE USERINFO PIN='.(800000 + $file->id), explode(':', $this->poll(), 3)[2]);
        $this->asTenant($club, fn () => $this->assertSame('remove', DeviceCommand::latest('id')->value('kind')));
        $this->report($this->asTenant($club, fn () => (int) DeviceCommand::latest('id')->value('id')));

        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $file))
            ->assertJsonPath('on_device', false)->assertJsonPath('steps', [])->assertJsonPath('removal.0.status', 'done');
        $this->asTenant($club, fn () => $this->assertSame(0, AccessCredential::count()));
    }

    public function test_an_old_staff_number_by_account_is_deleted_and_forgotten_too(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $account = $this->staff($club, 'reception', ['name' => 'ريم']);
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'ريم', 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $old = (string) (900000 + $account->id);
        $this->asTenant($club, function () use ($account, $file, $device, $old) {
            AccessCredential::create(['holder_type' => 'user', 'holder_id' => $account->id, 'type' => 'fingerprint', 'identifier' => $old]);
            foreach (['user', 'enroll_face', 'enroll_finger'] as $kind) {
                DeviceCommand::create(['access_device_id' => $device->id, 'employee_id' => $file->id, 'user_id' => $account->id, 'kind' => $kind, 'pin' => $old, 'status' => DeviceCommand::DONE]);
            }
        });

        $this->actingAs($owner)->postJson(route('club.employees.device-remove', $file))->assertOk();
        $line = $this->poll();
        $this->assertSame("DATA DELETE USERINFO PIN={$old}", explode(':', $line, 3)[2]);
        $this->report($this->idOf($line));
        $this->asTenant($club, fn () => $this->assertSame(0, AccessCredential::count()));
    }

    public function test_an_ended_staff_member_can_be_removed_and_restoring_her_service_sends_nothing(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        [, $file] = $this->staffOnDevice($club, $device);
        $this->asTenant($club, function () use ($file) {
            $file->forceFill(['status' => 'terminated'])->save();
            app(ZkPushCommands::class)->setStaffAccess($file, true, null);
        });
        $this->runAll();

        $this->actingAs($owner)->postJson(route('club.employees.device-remove', $file))->assertOk();
        $this->runAll();

        $sent = $this->asTenant($club, fn () => app(ZkPushCommands::class)->setStaffAccess($file->fresh(), false, null));
        $this->assertCount(0, $sent);
        $this->assertSame('OK', $this->poll());
    }

    public function test_a_staff_number_linked_by_hand_is_never_deleted_from_here(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        $owner = $this->owner($club);
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'هدى', 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'employee', 'holder_id' => $file->id, 'type' => 'fingerprint', 'identifier' => '3']));

        $this->actingAs($owner)->postJson(route('club.employees.device-remove', $file))->assertStatus(422);
        $this->asTenant($club, fn () => $this->assertSame(0, DeviceCommand::count()));
    }

    /** Review I1: an enrollment that slipped in after the removal (pressed at the same moment) keeps the number. */
    public function test_a_removal_overtaken_by_a_new_enrollment_does_not_forget_the_number(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->memberOnDevice($club, $device, $owner);
        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertOk();
        $line = $this->poll();
        $this->asTenant($club, function () use ($device, $member, $owner) {
            foreach (DeviceCommand::ENROLLMENT as $kind) {
                DeviceCommand::create(['access_device_id' => $device->id, 'member_id' => $member->id, 'created_by' => $owner->id, 'kind' => $kind, 'pin' => $this->pinOf($member), 'status' => DeviceCommand::QUEUED]);
            }
        });

        $this->report($this->idOf($line));

        $this->actingAs($owner)->getJson(route('club.members.device-enrollment', $member))->assertJsonPath('on_device', true);
    }

    /** Review I2: enrolled again after a removal, she is on the device only once her face and finger are taken. */
    public function test_a_staff_member_enrolled_again_is_on_the_device_only_when_her_prints_are_taken(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        [, $file] = $this->staffOnDevice($club, $device, false);
        $this->asTenant($club, fn () => app(ZkPushCommands::class)->setStaffAccess($file, true, null));
        $this->runAll();
        $this->actingAs($owner)->postJson(route('club.employees.device-remove', $file))->assertOk();
        $this->runAll();

        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $file), ['device_id' => $device->id])->assertOk()
            ->assertJsonPath('on_device', false)->assertJsonPath('suspended', false)->assertJsonCount(3, 'steps');
        $this->actingAs($owner)->get(route('club.employees.index'))
            ->assertInertia(fn ($p) => $p->where('employees', fn ($rows) => collect($rows)->firstWhere('id', $file->id)['on_device'] === false));

        $this->runAll();
        $this->actingAs($owner)->get(route('club.employees.index'))
            ->assertInertia(fn ($p) => $p->where('employees', function ($rows) use ($file) {
                $row = collect($rows)->firstWhere('id', $file->id);

                return $row['on_device'] === true && $row['device_suspended'] === false;
            }));
    }

    /** Review I3 and I4: a device that failed keeps her real state there, and pressing again goes only to it. */
    public function test_a_partly_done_removal_keeps_her_state_and_goes_again_only_where_it_failed(): void
    {
        $club = $this->club();
        $first = $this->pushDevice($club);
        $second = $this->pushDevice($club, 'SECOND0000001');
        $owner = $this->owner($club);
        [, $file] = $this->staffOnDevice($club, $first, false);
        $this->asTenant($club, fn () => app(ZkPushCommands::class)->enrollStaff($second, $file, null));
        $this->runAll('SECOND0000001');
        $this->asTenant($club, function () use ($file) {
            $file->forceFill(['status' => 'terminated'])->save();
            app(ZkPushCommands::class)->setStaffAccess($file, true, null);
        });
        $this->runAll();
        $this->runAll('SECOND0000001');

        $this->actingAs($owner)->postJson(route('club.employees.device-remove', $file))->assertOk();
        $this->report($this->idOf($this->poll()));
        $this->report($this->idOf($this->poll('SECOND0000001')), -1004, 'SECOND0000001');

        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $file))
            ->assertJsonPath('on_device', true)->assertJsonPath('suspended', true)->assertJsonCount(2, 'access');

        $this->actingAs($owner)->postJson(route('club.employees.device-remove', $file))->assertOk();
        $this->assertSame('OK', $this->poll());
        $this->runAll('SECOND0000001');
        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $file))->assertJsonPath('on_device', false);
        $this->asTenant($club, fn () => $this->assertSame(1, DeviceCommand::where('access_device_id', $first->id)->where('kind', 'remove')->count()));
    }

    /** Review I5: a removal waiting for a device that does not connect can be cancelled; an ended employee is stopped again. */
    public function test_a_waiting_removal_can_be_cancelled(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        [, $file] = $this->staffOnDevice($club, $device, false);
        $this->asTenant($club, function () use ($file) {
            $file->forceFill(['status' => 'terminated'])->save();
            app(ZkPushCommands::class)->setStaffAccess($file, true, null);
        });
        $this->runAll();
        $this->actingAs($owner)->postJson(route('club.employees.device-remove', $file))->assertOk();

        $this->actingAs($owner)->postJson(route('club.employees.device-remove-cancel', $file))->assertOk()
            ->assertJsonPath('on_device', true)->assertJsonPath('removal.0.status', 'cancelled');

        // Her service has ended: the suspend is sent again, never the cancelled delete.
        $line = $this->poll();
        $this->assertStringContainsString('DATA UPDATE USERINFO', $line);
        $this->assertStringNotContainsString('DELETE', $line);
    }

    public function test_a_member_cancels_a_waiting_removal_and_can_be_suspended_again(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->memberOnDevice($club, $device, $owner);
        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertOk();

        $this->actingAs($owner)->postJson(route('club.members.device-remove-cancel', $member))->assertOk()->assertJsonPath('on_device', true);
        $this->actingAs($owner)->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])->assertOk();
        $this->assertStringContainsString('DATA UPDATE USERINFO', $this->poll());
    }

    public function test_a_member_number_without_digits_never_counts_as_one_the_system_gave(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->member($club);
        $this->asTenant($club, function () use ($member) {
            Member::whereKey($member->id)->update(['member_no' => 'VIP']);
            AccessCredential::create(['holder_type' => 'member', 'holder_id' => $member->id, 'type' => 'fingerprint', 'identifier' => '100000']);
        });

        $this->actingAs($owner)->postJson(route('club.members.device-remove', $member))->assertStatus(422);
        $this->asTenant($club, fn () => $this->assertSame(0, DeviceCommand::count()));
    }
}
