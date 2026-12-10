<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Access\ZkPush\ZkPushProtocol;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * ZKTeco PUSH, phase 2, enrollment (docs/DEVICES.md): reception presses «ابدأ على الجهاز» for a new member; the
 * device is sent, one at a time, «add the member», «take the face», «take a finger»; its reports move each on, and
 * when the face and the finger are both taken the member is activated. Never a delete, never another club's device.
 */
class ZkPushCommandsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** A member with a paid membership: only such a member may have their prints taken. */
    private function paidMember(Tenant $club, array $attributes = []): Member
    {
        $member = $this->member($club, $attributes + ['enrolled' => false]);
        $this->activeMembership($club, $member);

        return $member->fresh();
    }

    private const SN = 'AJE1260501144';

    private function pushDevice(Tenant $club, string $serial = self::SN): AccessDevice
    {
        return $this->asTenant($club, function () use ($serial) {
            $device = new AccessDevice(['name' => 'جهاز البوابة', 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'serial_number' => $serial, 'purpose' => 'members', 'direction' => 'in']);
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

    public function test_the_whole_enrollment_runs_one_command_at_a_time_and_activates_the_member(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club, ['full_name' => "سارة\tالعلي"]);
        $reception = $this->staff($club, 'reception');
        $pin = (string) (100000 + (int) preg_replace('/\D/', '', $member->member_no));

        $this->actingAs($reception)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])
            ->assertOk()->assertJsonPath('pin', $pin)->assertJsonPath('steps.0.status', 'queued')->assertJsonCount(3, 'steps');

        $add = $this->poll();
        $this->assertSame('DATA UPDATE USERINFO PIN='.$pin."\tName=سارة العلي\tPri=0\tPasswd=\tCard=\tGrp=1\tTZ=0000000100000000\tVerify=-1", explode(':', $add, 3)[2]);
        $this->assertSame('OK', $this->poll(), 'Nothing else is sent while a command is out.');

        $this->report($this->idOf($add), 0);
        $face = $this->poll();
        $this->assertSame("ENROLL_BIO TYPE=9\tNO=0\tPIN={$pin}\tRETRY=3\tOVERWRITE=0", explode(':', $face, 3)[2]);
        $this->report($this->idOf($face), 0);

        $finger = $this->poll();
        $this->assertSame("ENROLL_FP PIN={$pin}\tFID=6\tRETRY=3\tOVERWRITE=0", explode(':', $finger, 3)[2]);
        $this->assertNull($this->asTenant($club, fn () => Member::findOrFail($member->id)->enrolled_at), 'Not before both prints are taken.');
        $this->report($this->idOf($finger), 0);

        $this->assertSame('OK', $this->poll());
        $this->asTenant($club, function () use ($member, $reception, $pin) {
            $fresh = Member::findOrFail($member->id);
            $this->assertNotNull($fresh->enrolled_at);
            $this->assertSame($reception->id, (int) $fresh->enrolled_by);
            $this->assertTrue(AccessCredential::where('holder_type', 'member')->where('holder_id', $member->id)->where('type', 'fingerprint')->where('identifier', $pin)->exists());
        });
        $this->actingAs($reception)->getJson(route('club.members.device-enrollment', $member))->assertOk()
            ->assertJsonPath('enrolled', true)->assertJsonPath('steps.2.status', 'done');
    }

    public function test_a_failed_add_cancels_the_rest_and_a_failed_print_does_not_activate(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club);
        $owner = $this->owner($club);

        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        $this->report($this->idOf($this->poll()), -1004);
        $this->assertSame('OK', $this->poll());
        $this->assertSame(['failed', 'cancelled', 'cancelled'], $this->asTenant($club, fn () => DeviceCommand::orderBy('id')->pluck('status')->all()));

        // Again: the face is not taken, the finger is.
        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        $this->report($this->idOf($this->poll()), 0);
        $this->report($this->idOf($this->poll()), -1);
        $this->report($this->idOf($this->poll()), 0);
        $this->assertNull($this->asTenant($club, fn () => Member::findOrFail($member->id)->enrolled_at));
    }

    public function test_an_unanswered_command_runs_out_of_time_and_the_queue_moves_on(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club);

        $this->actingAs($this->owner($club))->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        $this->report($this->idOf($this->poll()), 0);
        $face = $this->poll();

        $this->travel(DeviceCommand::WAIT_SECONDS['enroll_face'] + 1)->seconds();
        $finger = $this->poll();
        $this->assertStringContainsString('ENROLL_FP', $finger);
        $this->assertSame('expired', $this->asTenant($club, fn () => DeviceCommand::findOrFail($this->idOf($face))->status));

        // A late report still counts.
        $this->report($this->idOf($face), 0);
        $this->report($this->idOf($finger), 0);
        $this->assertNotNull($this->asTenant($club, fn () => Member::findOrFail($member->id)->enrolled_at));
    }

    public function test_one_round_at_a_time_and_the_device_number_must_be_the_members_own(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club);
        $other = $this->paidMember($club);
        $owner = $this->owner($club);

        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertStatus(422);

        $pin = (string) (100000 + (int) preg_replace('/\D/', '', $other->member_no));
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'member', 'holder_id' => $member->id, 'type' => 'fingerprint', 'identifier' => $pin]));
        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $other), ['device_id' => $device->id])->assertStatus(422);
    }

    public function test_another_clubs_device_neither_takes_nor_reports_on_these_commands(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club);
        $otherClub = $this->club('Other');
        $otherDevice = $this->pushDevice($otherClub, 'OTHER0000001');

        $this->actingAs($this->owner($club))->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        $this->actingAs($this->owner($otherClub))->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $otherDevice->id])->assertNotFound();

        $this->assertSame('OK', $this->poll('OTHER0000001'));
        $id = $this->idOf($this->poll());
        $this->report($id, 0, 'OTHER0000001');
        $this->assertSame('sent', $this->asTenant($club, fn () => DeviceCommand::findOrFail($id)->status));
    }

    public function test_staff_without_the_permission_cannot_start_it(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club);

        $this->actingAs($this->staff($club, 'cashier'))->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertForbidden();
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::count()));
    }

    public function test_only_the_known_commands_can_be_built_and_never_a_delete(): void
    {
        foreach (['delete', 'DATA DELETE USERINFO', 'clear'] as $kind) {
            try {
                ZkPushProtocol::command(1, $kind, '100001');
                $this->fail("{$kind} was built.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        ZkPushProtocol::command(1, 'user', "1\tPri=14");
    }

    /** «حذف من الجهاز» (2026-12-08): one user by its number, and only a number the system could have given. */
    public function test_remove_deletes_exactly_one_user_and_never_a_low_number(): void
    {
        $this->assertSame('C:7:DATA DELETE USERINFO PIN=100001', ZkPushProtocol::command(7, 'remove', '100001'));
        $this->assertSame('C:8:DATA DELETE USERINFO PIN=800012', ZkPushProtocol::command(8, 'remove', '800012'));
        foreach (['1', '99999', '', "100001\tX", '0100001', '100001 '] as $pin) {
            try {
                ZkPushProtocol::command(1, 'remove', $pin);
                $this->fail("remove was built for [{$pin}].");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_devices_reports_are_read_line_by_line(): void
    {
        $this->assertSame([7 => 0, 8 => -1004], ZkPushProtocol::results("ID=7&Return=0&CMD=DATA\r\nID=8&Return=-1004&CMD=ENROLL_FP\nID=x&Return=0\nID=9&ID=10&Return=0\n"));
    }

    /** Enroll the member through the device as reception would, every command reported done. */
    private function enrolled(Tenant $club, AccessDevice $device, Member $member): void
    {
        $this->actingAs($this->owner($club))->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        foreach (range(1, 3) as $step) {
            $this->report($this->idOf($this->poll()), 0);
        }
    }

    public function test_suspend_keeps_the_member_on_the_device_and_refuses_them_then_resume_lets_them_in(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club, ['full_name' => 'سارة']);
        $this->enrolled($club, $device, $member);
        $reception = $this->staff($club, 'reception');
        $pin = (string) (100000 + (int) preg_replace('/\D/', '', $member->member_no));

        $this->actingAs($reception)->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])
            ->assertOk()->assertJsonPath('suspended', true)->assertJsonPath('access.0.kind', 'suspend')->assertJsonPath('access.0.status', 'queued');
        $line = $this->poll();
        // The same user, a secret password of 8 digits and the verification mode the server is set to (3 by default).
        $this->assertMatchesRegularExpression("/^DATA UPDATE USERINFO PIN={$pin}\tName=سارة\tPri=0\tPasswd=\\d{8}\tCard=\tGrp=1\tTZ=0000000100000000\tVerify=3$/u", explode(':', $line, 3)[2]);
        $this->assertStringNotContainsStringIgnoringCase('DELETE', $line);
        $this->report($this->idOf($line), 0);
        $this->asTenant($club, fn () => $this->assertSame($reception->id, (int) Member::findOrFail($member->id)->device_suspended_by));
        $this->actingAs($reception)->get(route('club.members.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('members.data.0.device_suspended', true));

        $this->actingAs($reception)->postJson(route('club.members.device-access', $member), ['action' => 'resume'])
            ->assertOk()->assertJsonPath('suspended', false);
        $line = $this->poll();
        $this->assertSame("DATA UPDATE USERINFO PIN={$pin}\tName=سارة\tPri=0\tPasswd=\tCard=\tGrp=1\tTZ=0000000100000000\tVerify=-1", explode(':', $line, 3)[2]);
        $this->report($this->idOf($line), 0);
        $this->actingAs($reception)->getJson(route('club.members.device-enrollment', $member))
            ->assertJsonPath('suspended', false)->assertJsonPath('access.0.kind', 'resume')->assertJsonPath('access.0.status', 'done');
        $this->assertNotNull($this->asTenant($club, fn () => Member::findOrFail($member->id)->enrolled_at), 'Suspending touches no enrollment.');
    }

    public function test_the_latest_press_wins_and_a_member_not_on_the_device_cannot_be_suspended(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club);
        $owner = $this->owner($club);

        $this->actingAs($owner)->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])->assertStatus(422);
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::count()));

        $this->enrolled($club, $device, $member);
        $this->actingAs($owner)->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])->assertOk();
        $this->actingAs($owner)->postJson(route('club.members.device-access', $member), ['action' => 'resume'])->assertOk();

        $this->assertStringEndsWith("Passwd=\tCard=\tGrp=1\tTZ=0000000100000000\tVerify=-1", $this->poll(), 'The suspend still waiting is not sent.');
        $this->assertSame(['cancelled', 'sent'], $this->asTenant($club, fn () => DeviceCommand::whereIn('kind', DeviceCommand::ACCESS)->orderBy('id')->pluck('status')->all()));
    }

    public function test_only_who_manages_members_can_suspend(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->paidMember($club);
        $this->enrolled($club, $device, $member);

        $this->actingAs($this->staff($club, 'cashier'))->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])->assertForbidden();
        $this->actingAs($this->owner($club))->postJson(route('club.members.device-access', $member), ['action' => 'delete'])->assertStatus(422);
        $this->assertFalse($this->asTenant($club, fn () => Member::findOrFail($member->id)->isDeviceSuspended()));
    }

    public function test_the_suspend_is_set_on_the_server_and_only_plain_numbers_reach_the_device(): void
    {
        config(['services.zk_push.suspend' => ['verify' => '1', 'group' => '2', 'tz' => '0001000000000000']]);
        $line = ZkPushProtocol::command(5, 'suspend', '100001', 'سارة');
        $this->assertMatchesRegularExpression("/^C:5:DATA UPDATE USERINFO PIN=100001\tName=سارة\tPri=0\tPasswd=\\d{8}\tCard=\tGrp=2\tTZ=0001000000000000\tVerify=1$/u", $line);
        $this->assertNotSame($line, ZkPushProtocol::command(5, 'suspend', '100001', 'سارة'), 'a new password every time');

        config(['services.zk_push.suspend' => ['verify' => "3\tPri=14", 'group' => 'x', 'tz' => '1']]);
        $this->assertMatchesRegularExpression("/^C:5:DATA UPDATE USERINFO PIN=100001\tName=سارة\tPri=0\tPasswd=\\d{8}\tCard=\tGrp=1\tTZ=0000000100000000\tVerify=-1$/u", ZkPushProtocol::command(5, 'suspend', '100001', 'سارة'));
    }
}
