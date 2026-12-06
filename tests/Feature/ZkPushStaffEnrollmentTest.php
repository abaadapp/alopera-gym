<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Staff on the door device (owner's decision, 2026-12-05): from her file, the device adds her and takes her face and
 * finger, so her punches become attendance; her number is 900000 plus her account's; the end of her service stops her
 * at the door, and its reversal lets her in again. Never a delete.
 */
class ZkPushStaffEnrollmentTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const SN = 'AJE1260501144';

    private function pushDevice(Tenant $club, string $purpose = 'both', string $serial = self::SN): AccessDevice
    {
        return $this->asTenant($club, function () use ($serial, $purpose) {
            $device = new AccessDevice(['name' => 'جهاز البوابة '.$purpose, 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'serial_number' => $serial, 'purpose' => $purpose, 'direction' => 'in']);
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

    private function report(int $id, int $code, string $serial = self::SN): void
    {
        $this->device('POST', '/iclock/devicecmd?SN='.$serial, "ID={$id}&Return={$code}&CMD=DATA\n")->assertOk()->assertContent('OK');
    }

    private function idOf(string $line): int
    {
        $this->assertMatchesRegularExpression('/^C:\d+:/', $line);

        return (int) explode(':', $line)[1];
    }

    /** A staff member with a sign-in account and her employee file. @return array{0: User, 1: Employee} */
    private function staffMember(Tenant $club, string $name = 'منى', array $employee = []): array
    {
        $account = $this->staff($club, 'reception', ['name' => $name]);
        $file = $this->asTenant($club, fn () => Employee::create($employee + ['name' => $name, 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));

        return [$account, $file];
    }

    private function onDeviceByHand(Tenant $club, User $account, string $pin = '555'): void
    {
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'user', 'holder_id' => $account->id, 'type' => 'fingerprint', 'identifier' => $pin, 'label' => 'جهاز البصمة']));
    }

    public function test_a_staff_enrollment_runs_add_face_finger_with_her_staff_number(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account] = $this->staffMember($club);
        $pin = (string) (900000 + $account->id);

        $this->asTenant($club, fn () => app(ZkPushCommands::class)->enrollStaff($device, $account, null));

        $add = $this->poll();
        $this->assertStringStartsWith('DATA UPDATE USERINFO PIN='.$pin."\tName=منى\tPri=0", explode(':', $add, 3)[2]);
        $this->report($this->idOf($add), 0);
        $face = $this->poll();
        $this->assertStringContainsString("PIN={$pin}", $face);
        $this->report($this->idOf($face), 0);
        $finger = $this->poll();
        $this->assertStringStartsWith('ENROLL_FP', explode(':', $finger, 3)[2]);
        $this->report($this->idOf($finger), 0);

        $this->asTenant($club, function () use ($account, $pin) {
            $this->assertTrue(ZkPushCommands::staffOnDevice($account));
            $this->assertSame($pin, ZkPushCommands::staffDevicePin($account));
            $this->assertSame(3, DeviceCommand::where('user_id', $account->id)->whereNull('member_id')->count());
        });
    }

    public function test_a_staff_number_held_by_someone_else_is_refused(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account] = $this->staffMember($club);
        $member = $this->member($club);
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'member', 'holder_id' => $member->id, 'type' => 'fingerprint', 'identifier' => (string) (900000 + $account->id)]));

        try {
            $this->asTenant($club, fn () => app(ZkPushCommands::class)->enrollStaff($device, $account, null));
            $this->fail('A number held by a member was used.');
        } catch (BusinessRuleException $e) {
            $this->assertSame('device.pin_taken', $e->rule);
        }
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::count()));
    }

    public function test_staff_and_member_progress_stay_apart(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account] = $this->staffMember($club);
        $member = $this->member($club);
        $this->activeMembership($club, $member); // only a member with a paid membership is enrolled
        $member = $member->fresh();

        $this->asTenant($club, function () use ($device, $account, $member) {
            app(ZkPushCommands::class)->enroll($device, $member, null);
            app(ZkPushCommands::class)->enrollStaff($device, $account, null);

            $this->assertCount(3, ZkPushCommands::progress($member));
            $this->assertSame(3, DeviceCommand::where('member_id', $member->id)->whereNull('user_id')->count());
            $staff = ZkPushCommands::staffProgress($account);
            $this->assertCount(3, $staff);
            $this->assertSame('إضافة الموظف إلى الجهاز', $staff[0]['label']);
        });
    }

    public function test_a_number_linked_by_hand_counts_as_on_the_device(): void
    {
        $club = $this->club();
        [$account] = $this->staffMember($club);
        $this->onDeviceByHand($club, $account);

        $this->asTenant($club, function () use ($account) {
            $this->assertTrue(ZkPushCommands::staffOnDevice($account));
            $this->assertSame('555', ZkPushCommands::staffPinFor($account));
        });
    }

    public function test_suspend_and_resume_go_to_every_staff_device(): void
    {
        $club = $this->club();
        $both = $this->pushDevice($club, 'both', 'SN-BOTH');
        $staffOnly = $this->pushDevice($club, 'staff', 'SN-STAFF');
        $this->pushDevice($club, 'members', 'SN-MEMBERS');
        [$account, $file] = $this->staffMember($club);
        $this->onDeviceByHand($club, $account);

        $this->asTenant($club, function () use ($account, $file, $both, $staffOnly) {
            $commands = app(ZkPushCommands::class);
            $suspended = $commands->setStaffAccess($account, $file->branch_id, true, null);
            $this->assertEqualsCanonicalizing([$both->id, $staffOnly->id], $suspended->pluck('access_device_id')->all());
            $this->assertTrue(ZkPushCommands::staffSuspended($account));

            $commands->setStaffAccess($account, $file->branch_id, false, null);
            $this->assertFalse(ZkPushCommands::staffSuspended($account));
            $this->assertSame(2, DeviceCommand::where('user_id', $account->id)->where('kind', 'resume')->where('status', DeviceCommand::QUEUED)->count());
            $this->assertSame(2, DeviceCommand::where('user_id', $account->id)->where('kind', 'suspend')->where('status', DeviceCommand::CANCELLED)->count());
        });
    }

    public function test_suspending_staff_not_on_the_device_does_nothing(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        [$account, $file] = $this->staffMember($club);

        $this->asTenant($club, function () use ($account, $file) {
            $this->assertCount(0, app(ZkPushCommands::class)->setStaffAccess($account, $file->branch_id, true, null));
            $this->assertSame(0, DeviceCommand::count());
        });
    }

    public function test_the_owner_starts_it_from_the_employee_file(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account, $file] = $this->staffMember($club);
        $owner = $this->staff($club, 'owner');

        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $file))
            ->assertOk()->assertJsonPath('on_device', false)->assertJsonPath('devices.0.id', $device->id);
        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $file), ['device_id' => $device->id])
            ->assertOk()->assertJsonPath('pin', (string) (900000 + $account->id))->assertJsonCount(3, 'steps')
            ->assertJsonPath('steps.0.status', 'queued')->assertJsonPath('steps.0.label', 'إضافة الموظف إلى الجهاز');
    }

    public function test_reception_without_the_permission_cannot(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [, $file] = $this->staffMember($club);

        $this->actingAs($this->staff($club, 'reception'))->postJson(route('club.employees.device-enrollment.store', $file), ['device_id' => $device->id])->assertForbidden();
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::count()));
    }

    public function test_no_account_or_ended_service_or_a_members_only_device_is_refused(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $membersOnly = $this->pushDevice($club, 'members', 'SN-MEMBERS');
        $owner = $this->staff($club, 'owner');
        $noAccount = $this->asTenant($club, fn () => Employee::create(['name' => 'هدى', 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        [, $ended] = $this->staffMember($club, 'ريم', ['status' => 'terminated']);
        [, $file] = $this->staffMember($club, 'منى');

        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $noAccount), ['device_id' => $device->id])->assertStatus(422);
        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $ended), ['device_id' => $device->id])->assertStatus(422);
        $this->actingAs($owner)->postJson(route('club.employees.device-enrollment.store', $file), ['device_id' => $membersOnly->id])->assertStatus(422);
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::count()));
    }

    public function test_ending_service_stops_them_at_the_door_and_return_lets_them_in(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account, $file] = $this->staffMember($club);
        $this->onDeviceByHand($club, $account);
        $owner = $this->staff($club, 'owner');
        $data = ['name' => 'منى', 'basic_salary' => '300.000', 'payment_method' => 'cash'];

        $this->actingAs($owner)->put(route('club.employees.update', $file), $data + ['status' => 'terminated'])->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($account, $device) {
            $suspend = DeviceCommand::where('user_id', $account->id)->where('kind', 'suspend')->sole();
            $this->assertSame($device->id, $suspend->access_device_id);
            $this->assertSame(DeviceCommand::QUEUED, $suspend->status);
            $this->assertTrue(ZkPushCommands::staffSuspended($account));
        });

        $this->actingAs($owner)->put(route('club.employees.update', $file), $data + ['status' => 'active'])->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($account) {
            $this->assertSame(1, DeviceCommand::where('user_id', $account->id)->where('kind', 'resume')->where('status', DeviceCommand::QUEUED)->count());
            $this->assertFalse(ZkPushCommands::staffSuspended($account));
        });
    }

    public function test_ending_service_for_someone_not_on_the_device_sends_nothing(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        [, $file] = $this->staffMember($club);

        $this->actingAs($this->staff($club, 'owner'))->put(route('club.employees.update', $file), ['name' => 'منى', 'status' => 'terminated', 'basic_salary' => '300.000', 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors();
        $this->assertSame('terminated', $this->asTenant($club, fn () => $file->fresh()->status));
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::count()));
    }

    /** Put on the device by the system: add, face and finger all reported done. */
    private function enrolledBySystem(Tenant $club, AccessDevice $device, User $account): void
    {
        $this->asTenant($club, fn () => app(ZkPushCommands::class)->enrollStaff($device, $account, null));
        foreach (range(1, 3) as $step) {
            $this->report($this->idOf($this->poll($device->serial_number)), 0, $device->serial_number);
        }
    }

    public function test_ending_service_reaches_the_device_she_is_on_even_after_it_changed_purpose(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account, $file] = $this->staffMember($club);
        $this->enrolledBySystem($club, $device, $account);
        // Later the device is set for members only: she is still on it, and its door must stop her.
        $this->asTenant($club, fn () => $device->forceFill(['purpose' => 'members'])->save());

        $this->actingAs($this->staff($club, 'owner'))->put(route('club.employees.update', $file), ['name' => 'منى', 'status' => 'terminated', 'basic_salary' => '300.000', 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors();

        $this->assertSame([$device->id], $this->asTenant($club, fn () => DeviceCommand::where('user_id', $account->id)->where('kind', 'suspend')->pluck('access_device_id')->all()));
    }

    public function test_the_card_shows_each_devices_result_and_resends_a_failed_suspend(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account, $file] = $this->staffMember($club);
        $this->enrolledBySystem($club, $device, $account);
        $owner = $this->staff($club, 'owner');
        $this->actingAs($owner)->put(route('club.employees.update', $file), ['name' => 'منى', 'status' => 'terminated', 'basic_salary' => '300.000', 'payment_method' => 'cash']);

        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $file))->assertJsonPath('access.0.status', 'queued')->assertJsonPath('access.0.kind', 'suspend');
        $this->report($this->idOf($this->poll()), -1);
        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $file))->assertJsonPath('access.0.status', 'failed');

        $this->actingAs($owner)->postJson(route('club.employees.device-access', $file))->assertOk()->assertJsonPath('access.0.status', 'queued');
        $this->assertSame(2, $this->asTenant($club, fn () => DeviceCommand::where('user_id', $account->id)->where('kind', 'suspend')->count()));
    }

    public function test_a_hand_linked_number_is_enrolled_without_rewriting_the_device_user(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account] = $this->staffMember($club);
        $this->onDeviceByHand($club, $account, '7');

        $this->asTenant($club, function () use ($device, $account) {
            $queued = app(ZkPushCommands::class)->enrollStaff($device, $account, null);
            $this->assertSame(['enroll_face', 'enroll_finger'], $queued->pluck('kind')->all());
            $this->assertSame(['enroll_face', 'enroll_finger'], array_column(ZkPushCommands::staffProgress($account), 'kind'));
        });
        $this->assertStringStartsWith('ENROLL_BIO', explode(':', $this->poll(), 3)[2]);
    }

    public function test_ending_service_cancels_a_waiting_enrollment(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account, $file] = $this->staffMember($club);
        $this->asTenant($club, fn () => app(ZkPushCommands::class)->enrollStaff($device, $account, null));

        $this->actingAs($this->staff($club, 'owner'))->put(route('club.employees.update', $file), ['name' => 'منى', 'status' => 'terminated', 'basic_salary' => '300.000', 'payment_method' => 'cash']);

        $this->asTenant($club, function () use ($account) {
            $this->assertSame(3, DeviceCommand::where('user_id', $account->id)->whereIn('kind', DeviceCommand::ENROLLMENT)->where('status', DeviceCommand::CANCELLED)->count());
            $this->assertSame(1, DeviceCommand::where('user_id', $account->id)->where('kind', 'suspend')->where('status', DeviceCommand::QUEUED)->count());
        });
    }

    public function test_the_employees_list_marks_who_is_on_the_device(): void
    {
        $club = $this->club();
        [$on, $onFile] = $this->staffMember($club, 'منى');
        [, $offFile] = $this->staffMember($club, 'ريم');
        $this->onDeviceByHand($club, $on);

        $this->actingAs($this->staff($club, 'owner'))->get(route('club.employees.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Payroll/Employees')->where('employees', function ($rows) use ($onFile, $offFile) {
                $byId = collect($rows)->keyBy('id');

                return $byId[$onFile->id]['on_device'] === true && $byId[$offFile->id]['on_device'] === false;
            }));
    }

    public function test_the_employees_list_marks_a_stopped_employee_as_stopped_on_the_device(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        [$account, $file] = $this->staffMember($club);
        $this->onDeviceByHand($club, $account);
        $owner = $this->staff($club, 'owner');
        $this->actingAs($owner)->put(route('club.employees.update', $file), ['name' => 'منى', 'status' => 'terminated', 'basic_salary' => '300.000', 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors();

        $this->actingAs($owner)->get(route('club.employees.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('employees', function ($rows) use ($file) {
                $row = collect($rows)->firstWhere('id', $file->id);

                return $row['on_device'] === true && $row['device_suspended'] === true;
            }));
    }

    public function test_the_employees_list_asks_the_device_tables_the_same_number_of_times_for_any_number_of_staff(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        $owner = $this->staff($club, 'owner');
        $deviceQueries = function () use ($owner): int {
            $count = 0;
            DB::listen(function ($query) use (&$count) {
                if (preg_match('/gym_device_commands|gym_access_credentials/', $query->sql)) {
                    $count++;
                }
            });
            $this->actingAs($owner)->get(route('club.employees.index'))->assertOk();
            DB::getEventDispatcher()->forget('Illuminate\Database\Events\QueryExecuted');

            return $count;
        };

        [$first] = $this->staffMember($club, 'منى');
        $this->onDeviceByHand($club, $first, '501');
        $one = $deviceQueries();
        foreach (['ريم', 'هند', 'سلمى'] as $i => $name) {
            [$more] = $this->staffMember($club, $name);
            $this->onDeviceByHand($club, $more, (string) (502 + $i));
        }

        $this->assertSame($one, $deviceQueries());
    }

    public function test_a_failed_add_with_no_one_behind_it_cancels_no_one_elses_commands(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account] = $this->staffMember($club);
        [$orphan, $waiting] = $this->asTenant($club, fn () => [
            // An «add» whose account was deleted since (user_id set null on delete).
            DeviceCommand::create(['access_device_id' => $device->id, 'kind' => 'user', 'pin' => '900999', 'status' => DeviceCommand::SENT, 'sent_at' => now()]),
            DeviceCommand::create(['access_device_id' => $device->id, 'user_id' => $account->id, 'kind' => 'resume', 'pin' => '555', 'status' => DeviceCommand::QUEUED]),
        ]);

        $this->report($orphan->id, -1);

        $this->assertSame(DeviceCommand::FAILED, $this->asTenant($club, fn () => $orphan->fresh()->status));
        $this->assertSame(DeviceCommand::QUEUED, $this->asTenant($club, fn () => $waiting->fresh()->status));
    }

    public function test_a_staff_number_held_by_another_account_is_refused(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account] = $this->staffMember($club, 'منى');
        [$other] = $this->staffMember($club, 'ريم');
        $this->onDeviceByHand($club, $other, (string) (900000 + $account->id));

        try {
            $this->asTenant($club, fn () => app(ZkPushCommands::class)->enrollStaff($device, $account, null));
            $this->fail('A number held by another account was used.');
        } catch (BusinessRuleException $e) {
            $this->assertSame('device.pin_taken', $e->rule);
        }
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::count()));
    }

    public function test_ending_the_service_of_an_employee_without_an_account_sends_nothing(): void
    {
        $club = $this->club();
        $this->pushDevice($club);
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'سعاد', 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));

        $this->actingAs($this->staff($club, 'owner'))->put(route('club.employees.update', $file), ['name' => 'سعاد', 'status' => 'terminated', 'basic_salary' => '300.000', 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors();
        $this->assertSame('terminated', $this->asTenant($club, fn () => $file->fresh()->status));
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::count()));
    }
}
