<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Access\AccessControlService;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\CheckIn;
use App\Modules\Gym\Models\DeviceEvent;
use App\Modules\Gym\Models\DevicePunch;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Gym\Services\MembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * ZKTeco PUSH entry records (ATTLOG, docs/DEVICES.md): the device lets people in by itself and sends a record of each
 * read. The system keeps each record once and logs it by the person's number on the device: a member's check-in judged
 * by her membership that day, a staff member's punch, or a number to link. Still nothing is sent to the device.
 */
class ZkPushAttendanceTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const SN = 'AJE1260501144';

    private const ATTLOG = '/iclock/cdata?SN='.self::SN.'&table=ATTLOG&Stamp=9999';

    protected function setUp(): void
    {
        parent::setUp();
        // 09:00 in Muscat: the device was listed then, and its records below come after.
        $this->travelTo(CarbonImmutable::parse('2026-12-05 09:00:00', 'Asia/Muscat'));
    }

    private function muscatClub(): Tenant
    {
        $club = $this->club();
        $club->forceFill(['timezone' => 'Asia/Muscat'])->save();

        return $club->fresh();
    }

    private function pushDevice(Tenant $club, array $attributes = []): AccessDevice
    {
        return $this->asTenant($club, function () use ($attributes) {
            $device = new AccessDevice($attributes + [
                'name' => 'بوابة المدخل', 'type' => 'fingerprint', 'driver' => 'zkteco_push',
                'serial_number' => self::SN, 'purpose' => 'both', 'direction' => 'in',
            ]);
            $device->issueToken();
            $device->save();

            return $device;
        });
    }

    private function link(Tenant $club, string $holderType, int $holderId, string $pin): void
    {
        $this->asTenant($club, fn () => AccessCredential::create(['holder_type' => $holderType, 'holder_id' => $holderId, 'type' => 'fingerprint', 'identifier' => $pin]));
    }

    private function send(string $body): TestResponse
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $this->call('POST', 'https://'.$host.self::ATTLOG, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '212.146.165.23'], $body);
    }

    /** A record line as the SpeedFace-V5L sends it (pushver 2.4.1): PIN, time, state, verify, work code, reserved… */
    private function line(string $pin, string $time, int $verify = 15, int $status = 0): string
    {
        return implode("\t", [$pin, $time, $status, $verify, 0, 0, 0, 0, 0, '', 0]);
    }

    public function test_a_linked_member_with_an_active_membership_is_logged_in_at_the_time_of_the_record(): void
    {
        $club = $this->muscatClub();
        $device = $this->pushDevice($club);
        $member = $this->member($club);
        $membership = $this->activeMembership($club, $member);
        $this->link($club, 'member', $member->id, '12');
        $this->travel(2)->hours();

        $this->send($this->line('12', '2026-12-05 10:30:00')."\n")->assertOk()->assertContent('OK: 1');

        $this->asTenant($club, function () use ($device, $member, $membership) {
            $checkIn = CheckIn::sole();
            $this->assertSame($member->id, $checkIn->member_id);
            $this->assertSame($membership->id, $checkIn->membership_id);
            $this->assertSame($device->id, $checkIn->access_device_id);
            $this->assertSame('allowed', $checkIn->result);
            $this->assertSame('face', $checkIn->method);
            $this->assertTrue($checkIn->checked_in_at->eq(CarbonImmutable::parse('2026-12-05 10:30:00', 'Asia/Muscat')), 'The time on the device, in the club\'s timezone.');
            $this->assertTrue(Member::find($member->id)->last_check_in_at->eq($checkIn->checked_in_at));

            $punch = DevicePunch::sole();
            $this->assertSame(['member', 'member', $member->id, $checkIn->id], [$punch->outcome, $punch->holder_type, $punch->holder_id, $punch->check_in_id]);
            $this->assertSame([0, 15], [$punch->status, $punch->verify]);
        });
    }

    public function test_a_record_sent_again_is_kept_once(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club);
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->link($club, 'member', $member->id, '12');
        $this->travel(2)->hours();

        $batch = $this->line('12', '2026-12-05 10:30:00')."\n".$this->line('12', '2026-12-05 10:33:00', 1)."\n";
        $this->send($batch)->assertContent('OK: 2');
        $this->send($batch)->assertContent('OK: 2');

        $this->asTenant($club, function () {
            $this->assertSame(2, DevicePunch::count());
            $this->assertSame(2, CheckIn::count());
            $this->assertSame(['allowed', 'duplicate'], CheckIn::orderBy('checked_in_at')->pluck('result')->all(), 'Three minutes later: inside the club\'s duplicate window (5 minutes).');
        });
    }

    public function test_an_expired_member_is_logged_as_denied_with_the_reason(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club);
        $member = $this->member($club);
        $this->activeMembership($club, $member, $this->plan($club, ['duration_value' => 1, 'duration_unit' => 'day']));
        $this->link($club, 'member', $member->id, '5');
        $this->travel(3)->days();
        $this->asTenant($club, fn () => app(MembershipService::class)->runDailyTransitions());

        $this->send($this->line('5', now('Asia/Muscat')->subMinute()->format('Y-m-d H:i:s')))->assertContent('OK: 1');

        $this->asTenant($club, function () {
            $this->assertSame(['denied', 'membership_expired'], [CheckIn::sole()->result, CheckIn::sole()->reason]);
            $this->assertSame('member', DevicePunch::sole()->outcome);
        });
    }

    public function test_a_linked_staff_member_is_punched_in_then_out(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club);
        $reception = $this->staff($club, 'reception');
        $this->link($club, 'user', $reception->id, '3');
        $this->travel(10)->hours();

        $this->send($this->line('3', '2026-12-05 09:05:00', 1)."\n".$this->line('3', '2026-12-05 17:02:00', 1))->assertContent('OK: 2');

        $this->asTenant($club, function () use ($reception) {
            $row = StaffAttendance::sole();
            $this->assertSame($reception->id, $row->user_id);
            $this->assertTrue($row->clock_in_at->eq(CarbonImmutable::parse('2026-12-05 09:05:00', 'Asia/Muscat')));
            $this->assertTrue($row->clock_out_at->eq(CarbonImmutable::parse('2026-12-05 17:02:00', 'Asia/Muscat')));
            $this->assertSame('fingerprint', $row->method);
            $this->assertSame(['staff', 'staff'], DevicePunch::orderBy('punched_at')->pluck('outcome')->all());
            $this->assertSame(0, CheckIn::count());
        });
    }

    public function test_the_owner_passes_the_door_and_is_in_neither_log(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club);
        $this->link($club, 'user', $this->owner($club)->id, '100');
        $this->travel(2)->hours();

        $this->send($this->line('100', '2026-12-05 10:00:00', 1)."\n".$this->line('100', '2026-12-05 10:30:00', 15)."\n")->assertOk();

        $this->asTenant($club, function () {
            $this->assertSame(['staff_door', 'staff_door'], DevicePunch::orderBy('id')->pluck('outcome')->all());
            $this->assertSame([0, 0], [CheckIn::count(), StaffAttendance::count()]);
        });
    }

    public function test_staff_on_a_members_only_device_is_kept_but_not_punched(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club, ['purpose' => 'members']);
        $reception = $this->staff($club, 'reception');
        $this->link($club, 'user', $reception->id, '3');
        $this->travel(1)->hours();

        $this->send($this->line('3', '2026-12-05 09:30:00', 1))->assertContent('OK: 1');

        $this->asTenant($club, function () {
            $this->assertSame('not_for_staff', DevicePunch::sole()->outcome);
            $this->assertSame(0, StaffAttendance::count());
        });
    }

    public function test_an_unlinked_number_is_kept_and_shown_to_the_owner_to_link(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club);
        $this->travel(1)->hours();

        $this->send($this->line('1', '2026-12-05 09:20:00')."\n".$this->line('1', '2026-12-05 09:40:00')."\n".$this->line('2', '2026-12-05 09:50:00'))->assertContent('OK: 3');

        $this->asTenant($club, function () {
            $this->assertSame(3, DevicePunch::where('outcome', 'unlinked')->count());
            $this->assertSame(0, CheckIn::count(), 'A number linked to nobody is not an entry of an unknown person.');
        });

        $this->actingAs($this->owner($club))->get(route('club.devices.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('devices.0.push.unlinked.0.pin', '2')
                ->where('devices.0.push.unlinked.1.pin', '1')
                ->where('devices.0.push.unlinked.1.scans', 2)
                ->where('devices.0.push.punches.0.pin', '2')
                ->where('devices.0.push.punches.0.outcome', 'unlinked'));

        // Once linked, the number leaves the list, and her next read is her entry.
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->link($club, 'member', $member->id, '1');
        $this->send($this->line('1', '2026-12-05 10:01:00'))->assertContent('OK: 1');

        $this->actingAs($this->owner($club))->get(route('club.devices.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('devices.0.push.unlinked', fn ($list) => collect($list)->pluck('pin')->all() === ['2'])
                ->where('devices.0.push.punches.0.who', $member->full_name)
                ->where('devices.0.push.punches.0.result', 'allowed'));
    }

    public function test_records_from_before_the_device_was_listed_are_shown_only(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club);
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->link($club, 'member', $member->id, '12');

        // The setup tests on the device, the day before it was added to the system.
        $this->send($this->line('12', '2026-12-04 16:00:00'))->assertContent('OK: 1');

        $this->asTenant($club, function () {
            $this->assertSame('before_listing', DevicePunch::sole()->outcome);
            $this->assertSame(0, CheckIn::count());
        });
    }

    public function test_a_clock_far_ahead_and_lines_that_are_no_record_are_passed_over(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club);

        $body = implode("\n", [
            $this->line('7', '2027-06-01 10:00:00'),
            'not a record',
            "7\t2026-13-45 10:00:00\t0\t15",
            "../etc\t2026-12-05 09:10:00\t0\t15",
            '',
        ]);
        $this->send($body)->assertContent('OK: 4');

        $this->asTenant($club, function () {
            $this->assertSame('bad_time', DevicePunch::sole()->outcome);
            $this->assertSame(1, DeviceEvent::where('kind', 'records_skipped')->count());
        });
    }

    public function test_records_stay_in_the_device_s_own_club(): void
    {
        $gym = $this->muscatClub();
        $other = $this->muscatClub();
        $this->pushDevice($gym);
        $foreign = $this->member($other);
        $this->activeMembership($other, $foreign);
        $this->link($other, 'member', $foreign->id, '12');
        $this->travel(1)->hours();

        $this->send($this->line('12', '2026-12-05 09:30:00'))->assertContent('OK: 1');

        $this->asTenant($gym, fn () => $this->assertSame('unlinked', DevicePunch::sole()->outcome));
        $this->asTenant($other, fn () => $this->assertSame(0, CheckIn::count() + DevicePunch::count()));
    }

    public function test_a_late_batch_shows_in_every_section_in_time_order(): void
    {
        $club = $this->muscatClub();
        $this->pushDevice($club);
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->link($club, 'member', $member->id, '100012');
        $this->travel(3)->hours();

        // Reception checks her in by hand at 11:50; the device, back online, then sends its 10:15 record.
        $this->asTenant($club, fn () => app(AccessControlService::class)->checkIn($member, 'manual'));
        $this->send($this->line('100012', '2026-12-05 10:15:00'))->assertContent('OK: 1');

        $owner = $this->owner($club);
        $this->actingAs($owner)->get(route('club.checkins.index', ['period' => 'today']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkins.data.0.method', 'manual')
                ->where('checkins.data.1.method', 'face')
                ->where('checkins.data.1.device', 'بوابة المدخل')
                ->where('checkins.data.1.member.id', $member->id));
        $this->actingAs($owner)->get(route('club.members.show', $member))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('checkins.1.method', 'face')->where('checkins.1.at', '2026-12-05 10:15'));
    }
}
