<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Access\ZkPush\ZkPushProtocol;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A ZKTeco device keeps the settings of its last handshake. One that shook hands before the system asked for entry
 * records sends none; the owner sees it on the device card and, without going to the device, has it take the settings
 * again: «refresh» (CHECK) or «reboot» (REBOOT). Either is done when the device shakes hands. Nothing is deleted.
 */
class ZkPushRefreshTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const SN = 'AJE1260501144';

    private const HANDSHAKE = '/iclock/cdata?SN='.self::SN.'&options=all&language=69&pushver=2.4.1&DeviceType=att&PushOptionsFlag=1';

    /** A device whose last handshake was before entry records were asked for: no trans_flag in what it took. */
    private function staleDevice(Tenant $club): AccessDevice
    {
        return $this->asTenant($club, function () {
            $device = new AccessDevice(['name' => 'جهاز البوابة', 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'serial_number' => self::SN, 'purpose' => 'members', 'direction' => 'in']);
            $device->issueToken();
            $device->forceFill(['last_seen_at' => now(), 'settings' => ['push' => ['pushver' => '2.4.1', 'device_type' => 'att', 'handshake_at' => now()->subHours(3)->toIso8601String()]]]);
            $device->save();

            return $device;
        });
    }

    private function device(string $method, string $uri, string $body = ''): TestResponse
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $this->call($method, 'https://'.$host.$uri, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '212.146.165.23'], $body);
    }

    private function card(Tenant $club): TestResponse
    {
        return $this->actingAs($this->owner($club))->get(route('club.devices.index'))->assertOk();
    }

    public function test_a_device_on_old_settings_is_shown_and_a_refresh_brings_it_up_to_date(): void
    {
        $club = $this->club();
        $device = $this->staleDevice($club);
        $this->card($club)->assertInertia(fn (Assert $page) => $page->where('devices.0.push.stale', true));

        $this->actingAs($this->owner($club))->post(route('club.devices.command', $device), ['kind' => 'refresh'])->assertSessionHasNoErrors();

        $line = (string) $this->device('GET', '/iclock/getrequest?SN='.self::SN)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/^C:\d+:CHECK$/', $line);
        $this->device('POST', '/iclock/devicecmd?SN='.self::SN, 'ID='.explode(':', $line)[1]."&Return=0&CMD=CHECK\n")->assertOk();

        // It takes the settings again: entry records asked for, the command done, the warning gone.
        $this->assertStringContainsString('TransFlag='.ZkPushProtocol::TRANS_FLAG, (string) $this->device('GET', self::HANDSHAKE)->getContent());
        $this->asTenant($club, fn () => $this->assertSame(DeviceCommand::DONE, DeviceCommand::sole()->status));
        $this->card($club)->assertInertia(fn (Assert $page) => $page
            ->where('devices.0.push.stale', false)
            ->where('devices.0.push.commands.0.kind', 'refresh')
            ->where('devices.0.push.commands.0.status', DeviceCommand::DONE));
    }

    public function test_a_reboot_is_done_when_the_device_comes_back_and_shakes_hands(): void
    {
        $club = $this->club();
        $device = $this->staleDevice($club);

        $this->actingAs($this->owner($club))->post(route('club.devices.command', $device), ['kind' => 'reboot'])->assertSessionHasNoErrors();
        $line = (string) $this->device('GET', '/iclock/getrequest?SN='.self::SN)->getContent();
        $this->assertMatchesRegularExpression('/^C:\d+:REBOOT$/', $line);
        $this->asTenant($club, fn () => $this->assertSame(DeviceCommand::SENT, DeviceCommand::sole()->status));

        // A restart sends no report: it comes back and shakes hands.
        $this->device('GET', self::HANDSHAKE)->assertOk();
        $this->asTenant($club, fn () => $this->assertSame(DeviceCommand::DONE, DeviceCommand::sole()->status));
        $this->assertSame('OK', (string) $this->device('GET', '/iclock/getrequest?SN='.self::SN)->getContent(), 'Nothing more is sent.');
    }

    public function test_one_of_each_at_a_time_only_the_owner_and_only_these_two(): void
    {
        $club = $this->club();
        $device = $this->staleDevice($club);
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.devices.command', $device), ['kind' => 'refresh']);
        $this->actingAs($owner)->post(route('club.devices.command', $device), ['kind' => 'refresh'])->assertSessionHasErrors();
        $this->actingAs($owner)->post(route('club.devices.command', $device), ['kind' => 'delete_all'])->assertSessionHasErrors('kind');
        $this->actingAs($this->staff($club, 'reception'))->post(route('club.devices.command', $device), ['kind' => 'reboot'])->assertForbidden();

        $this->asTenant($club, fn () => $this->assertSame(['refresh'], DeviceCommand::pluck('kind')->all()));
    }
}
