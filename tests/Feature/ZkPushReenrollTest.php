<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\DeviceEvent;
use App\Modules\Gym\Models\Member;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «إعادة تعيين البصمة» (owner's decision, 2026-12-07): for someone already on the door device, the face, the finger or
 * both are taken again and written over the old ones (OVERWRITE=1). No «add», no delete, and a suspend stays as it is.
 */
class ZkPushReenrollTest extends TestCase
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

    private function poll(): string
    {
        return (string) $this->device('GET', '/iclock/getrequest?SN='.self::SN)->assertOk()->getContent();
    }

    private function report(int $id, int $code = 0): void
    {
        $this->device('POST', '/iclock/devicecmd?SN='.self::SN, "ID={$id}&Return={$code}&CMD=DATA\n")->assertOk();
    }

    private function idOf(string $line): int
    {
        $this->assertMatchesRegularExpression('/^C:\d+:/', $line);

        return (int) explode(':', $line)[1];
    }

    /** Run every command waiting for the device, each reported done. */
    private function runAll(): void
    {
        while (($line = $this->poll()) !== 'OK' && str_starts_with($line, 'C:')) {
            $this->report($this->idOf($line));
        }
    }

    private function paidMemberOnDevice(Tenant $club, AccessDevice $device, User $by): Member
    {
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->actingAs($by)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        $this->runAll();

        return $member->fresh();
    }

    /** @return array{0: User, 1: Employee} */
    private function staffOnDevice(Tenant $club, AccessDevice $device): array
    {
        $account = $this->staff($club, 'reception', ['name' => 'منى']);
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'منى', 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->asTenant($club, fn () => app(ZkPushCommands::class)->enrollStaff($device, $account, null));
        $this->runAll();

        return [$account, $file];
    }

    public function test_a_member_resets_only_the_finger_and_the_device_writes_over_the_old_one(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->paidMemberOnDevice($club, $device, $owner);

        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'finger'])
            ->assertOk()->assertJsonCount(1, 'steps')
            ->assertJsonPath('steps.0.label', 'إعادة تسجيل بصمة الإصبع')->assertJsonPath('steps.0.status', 'queued');

        $line = $this->poll();
        $this->assertStringContainsString('ENROLL_FP', $line);
        $this->assertStringContainsString('OVERWRITE=1', $line);
        $this->report($this->idOf($line));
        $this->assertSame('OK', $this->poll());
        $this->actingAs($owner)->getJson(route('club.members.device-enrollment', $member))->assertJsonPath('steps.0.status', 'done');
    }

    public function test_both_takes_the_face_then_the_finger_again_without_adding_the_user(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->paidMemberOnDevice($club, $device, $owner);

        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'both'])
            ->assertOk()->assertJsonCount(2, 'steps')
            ->assertJsonPath('steps.0.label', 'إعادة تسجيل الوجه')->assertJsonPath('steps.1.label', 'إعادة تسجيل بصمة الإصبع');

        $face = $this->poll();
        $this->assertStringContainsString('ENROLL_BIO', $face);
        $this->assertStringContainsString('OVERWRITE=1', $face);
        $this->report($this->idOf($face));
        $finger = $this->poll();
        $this->assertStringContainsString('ENROLL_FP', $finger);
        $this->assertStringContainsString('OVERWRITE=1', $finger);
        $this->assertSame(1, $this->asTenant($club, fn () => DeviceCommand::where('member_id', $member->id)->where('kind', 'user')->count()));
    }

    public function test_a_first_enrollment_still_keeps_what_the_device_holds(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->actingAs($this->owner($club))->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();

        $this->report($this->idOf($this->poll()));
        $this->assertStringContainsString('OVERWRITE=0', $this->poll());
    }

    public function test_a_member_not_on_the_device_or_without_a_paid_membership_cannot_reset(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $fresh = $this->member($club);
        $this->activeMembership($club, $fresh);

        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $fresh), ['device_id' => $device->id, 'part' => 'face'])->assertStatus(422);

        $member = $this->paidMemberOnDevice($club, $device, $owner);
        $this->asTenant($club, fn () => $member->memberships()->update(['ends_on' => now()->subDays(3)->toDateString()]));
        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'face'])
            ->assertStatus(422)->assertJson(['message' => Member::NO_MEMBERSHIP_TO_ENROLL]);
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::where('status', DeviceCommand::QUEUED)->count()));
    }

    public function test_a_wrong_part_is_refused_and_one_round_at_a_time(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->paidMemberOnDevice($club, $device, $owner);

        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'user'])->assertStatus(422);
        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'face'])->assertOk();
        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'face'])->assertStatus(422);
        $this->assertSame(1, $this->asTenant($club, fn () => DeviceCommand::where('overwrite', true)->count()));
    }

    public function test_a_suspended_member_stays_suspended_after_a_reset(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->paidMemberOnDevice($club, $device, $owner);
        $this->actingAs($owner)->postJson(route('club.members.device-access', $member), ['action' => 'suspend'])->assertOk();
        $this->runAll();

        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'finger'])
            ->assertOk()->assertJsonPath('suspended', true);
        $this->runAll();
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::where('member_id', $member->id)->where('kind', 'resume')->count()));
    }

    public function test_a_staff_member_resets_her_face_from_her_file(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        [$account, $file] = $this->staffOnDevice($club, $device);
        $owner = $this->owner($club);

        $this->actingAs($owner)->postJson(route('club.employees.device-reenroll', $file), ['device_id' => $device->id, 'part' => 'face'])
            ->assertOk()->assertJsonPath('on_device', true)->assertJsonCount(1, 'steps')->assertJsonPath('steps.0.label', 'إعادة تسجيل الوجه');

        $line = $this->poll();
        $this->assertStringContainsString('ENROLL_BIO', $line);
        $this->assertStringContainsString('PIN='.(900000 + $account->id), $line);
        $this->assertStringContainsString('OVERWRITE=1', $line);
    }

    public function test_staff_not_on_the_device_ended_or_without_the_permission_cannot_reset(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $other = $this->staff($club, 'reception', ['name' => 'ريم']);
        $notOn = $this->asTenant($club, fn () => Employee::create(['name' => 'ريم', 'user_id' => $other->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->actingAs($owner)->postJson(route('club.employees.device-reenroll', $notOn), ['device_id' => $device->id, 'part' => 'face'])->assertStatus(422);

        [, $file] = $this->staffOnDevice($club, $device);
        $this->actingAs($this->staff($club, 'reception'))->postJson(route('club.employees.device-reenroll', $file), ['device_id' => $device->id, 'part' => 'face'])->assertForbidden();

        $this->asTenant($club, fn () => $file->forceFill(['status' => 'terminated'])->save());
        $this->actingAs($owner)->postJson(route('club.employees.device-reenroll', $file), ['device_id' => $device->id, 'part' => 'face'])->assertStatus(422);
        $this->assertSame(0, $this->asTenant($club, fn () => DeviceCommand::where('overwrite', true)->count()));
    }

    public function test_a_staff_member_linked_by_hand_stays_on_the_device_after_a_reset(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $account = $this->staff($club, 'reception', ['name' => 'هند']);
        $file = $this->asTenant($club, fn () => Employee::create(['name' => 'هند', 'user_id' => $account->id, 'basic_salary' => '300.000', 'status' => 'active', 'payment_method' => 'cash']));
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => 'user', 'holder_id' => $account->id, 'type' => 'fingerprint', 'identifier' => '555', 'label' => 'جهاز البصمة']));

        $this->actingAs($owner)->postJson(route('club.employees.device-reenroll', $file), ['device_id' => $device->id, 'part' => 'finger'])
            ->assertOk()->assertJsonPath('on_device', true);
        $line = $this->poll();
        $this->assertStringContainsString('PIN=555', $line);
        $this->report($this->idOf($line), -1);

        $this->actingAs($owner)->getJson(route('club.employees.device-enrollment', $file))->assertJsonPath('on_device', true);
        $this->actingAs($owner)->postJson(route('club.employees.device-reenroll', $file), ['device_id' => $device->id, 'part' => 'finger'])->assertOk();
    }

    public function test_the_device_log_says_which_commands_wrote_over_the_old_print(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);
        $owner = $this->owner($club);
        $member = $this->paidMemberOnDevice($club, $device, $owner);
        $this->actingAs($owner)->postJson(route('club.members.device-reenroll', $member), ['device_id' => $device->id, 'part' => 'finger'])->assertOk();

        $id = $this->idOf($this->poll());
        $this->report($id);

        $this->asTenant($club, function () use ($id) {
            $events = DeviceEvent::whereIn('kind', ['command_sent', 'command_done'])->get()->filter(fn (DeviceEvent $e) => ($e->context['command'] ?? null) === $id);
            $this->assertCount(2, $events);
            $this->assertTrue($events->every(fn (DeviceEvent $e) => ($e->context['overwrite'] ?? null) === true));
            $first = DeviceEvent::where('kind', 'command_sent')->orderBy('id')->first();
            $this->assertFalse($first->context['overwrite']);
        });
    }
}
