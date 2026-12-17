<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\CheckIn;
use App\Modules\Gym\Models\DeviceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * ZKTeco PUSH (docs/DEVICES.md): the club's SpeedFace-V5L (pushver 2.4.1, DeviceType=att) shakes hands, describes
 * itself and keeps in touch over HTTPS. Nothing is sent to it that reception did not ask for (ZkPushCommandsTest), no
 * fingerprint or face data is kept, and of its logs only the entry records are taken (ZkPushAttendanceTest).
 */
class ZkPushTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const SN = 'AJE1260501144';

    private const HANDSHAKE = '/iclock/cdata?SN='.self::SN.'&options=all&language=69&pushver=2.4.1&DeviceType=att&PushOptionsFlag=1';

    private function pushDevice(Tenant $club, array $attributes = []): AccessDevice
    {
        return $this->asTenant($club, function () use ($attributes) {
            $device = new AccessDevice($attributes + [
                'name' => 'بوابة المدخل', 'type' => 'fingerprint', 'driver' => 'zkteco_push',
                'serial_number' => self::SN, 'purpose' => 'members', 'direction' => 'in',
            ]);
            $device->issueToken();
            $device->save();

            return $device;
        });
    }

    /** A request as the device sends it: HTTPS, text body. */
    private function device(string $method, string $uri, string $body = '', bool $https = true): TestResponse
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $this->call($method, ($https ? 'https://' : 'http://').$host.$uri, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '212.146.165.23'], $body);
    }

    private function events(Tenant $club, string $kind): int
    {
        return $this->asTenant($club, fn () => DeviceEvent::where('kind', $kind)->count());
    }

    public function test_the_listed_device_shakes_hands_and_is_asked_for_its_entry_records_only(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);

        $response = $this->device('GET', self::HANDSHAKE)->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $text = $response->getContent();
        $this->assertStringStartsWith('GET OPTION FROM: '.self::SN."\n", $text);
        $this->assertStringContainsString("TransFlag=1000000000\n", $text, 'Entry records only: no user changes, templates or photos.');
        $this->assertStringContainsString("ATTLOGStamp=None\n", $text);
        $this->assertStringContainsString("Realtime=1\n", $text);
        $this->assertStringContainsString("PushProtocolVer=2.4.1\n", $text);
        $this->assertMatchesRegularExpression('/^TimeZone=-?\d+$/m', $text);

        $device = $this->asTenant($club, fn () => $device->fresh());
        $this->assertTrue($device->isOnline());
        $this->assertSame('212.146.165.23', $device->last_ip);
        $this->assertSame('2.4.1', $device->settings['push']['pushver']);
        $this->assertSame('att', $device->settings['push']['device_type']);
        $this->assertSame(1, $this->events($club, 'connected'));
    }

    public function test_its_description_is_kept_without_its_secrets_and_fills_the_model(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);

        $this->device('POST', '/iclock/cdata?SN='.self::SN.'&table=options',
            '~DeviceName=SpeedFace-V5L,FirmVer=Ver 8.0.4.3-20230317,UserCount=12,FPCount=20,FaceCount=9,FingerFunOn=1,FaceFunOn=1,PvFunOn=1,CommKey=123456,~AdminPassword=999')
            ->assertOk()->assertSeeText('OK');

        $device = $this->asTenant($club, fn () => $device->fresh());
        $options = $device->settings['push']['options'];
        $this->assertSame('SpeedFace-V5L', $options['~DeviceName']);
        $this->assertArrayNotHasKey('CommKey', $options);
        $this->assertArrayNotHasKey('~AdminPassword', $options);
        $this->assertSame('ZKTeco', $device->vendor);
        $this->assertSame('SpeedFace-V5L', $device->model);
        $this->assertSame('Ver 8.0.4.3-20230317', $device->settings['push']['firmware']);
        $this->assertStringNotContainsString('123456', json_encode($device->settings));
    }

    public function test_getrequest_carries_no_command_while_none_is_queued(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);

        foreach (['', '&INFO=Ver%208.0.4.3,12,20,345,192.168.3.2,10,7,15,9,111'] as $info) {
            $this->device('GET', '/iclock/getrequest?SN='.self::SN.$info)->assertOk()->assertContent('OK');
        }
        $this->device('POST', '/iclock/devicecmd?SN='.self::SN, 'ID=1&Return=0&CMD=DATA')->assertOk()->assertContent('OK');

        $info = $this->asTenant($club, fn () => $device->fresh()->settings['push']['info']);
        $this->assertSame(['firmware' => 'Ver 8.0.4.3', 'users' => '12', 'fingerprints' => '20', 'records' => '345', 'device_ip' => '192.168.3.2'], array_slice($info, 0, 5));
    }

    public function test_fingerprint_and_face_uploads_are_dropped_unread(): void
    {
        $club = $this->club();
        $this->pushDevice($club);

        foreach (['BIODATA', 'BIOPHOTO', 'FINGERTMP', 'USERPIC', 'ATTPHOTO'] as $table) {
            $this->device('POST', '/iclock/cdata?SN='.self::SN.'&table='.$table, "PIN=7\tTMP=SECRETTEMPLATEXYZ")->assertOk()->assertContent('OK');
        }

        foreach (['gym_device_events', 'gym_access_devices', 'audit_logs'] as $table) {
            if (DB::getSchemaBuilder()->hasTable($table)) {
                $rows = json_encode(DB::table($table)->get());
                $this->assertStringNotContainsString('SECRETTEMPLATEXYZ', $rows, "No template in {$table}.");
            }
        }
        $this->assertSame(1, $this->events($club, 'biometric_discarded'), 'Noted once in ten minutes, not once per upload.');
    }

    public function test_templates_sent_as_type_biodata_are_acknowledged_so_the_device_stops_resending(): void
    {
        $club = $this->club();
        $this->pushDevice($club);

        $this->device('POST', '/iclock/cdata?SN='.self::SN.'&type=BioData', "PIN=7\tTMP=SECRETTEMPLATEXYZ")->assertOk()->assertContent('OK');

        $this->assertStringNotContainsString('SECRETTEMPLATEXYZ', json_encode(DB::table('gym_device_events')->get()));
        $this->assertSame(1, $this->events($club, 'biometric_discarded'));
    }

    public function test_operation_logs_and_user_lists_are_not_taken_and_stay_on_the_device(): void
    {
        $club = $this->club();
        $this->pushDevice($club);

        foreach (['OPERLOG', 'USERINFO'] as $table) {
            $this->device('POST', '/iclock/cdata?SN='.self::SN.'&table='.$table, "OPLOG 4\t0\t2026-12-04 10:00:00\t0\t0\t0\t0")->assertStatus(503);
        }

        $this->assertSame(0, $this->asTenant($club, fn () => CheckIn::count()));
        $this->assertSame(1, $this->events($club, 'upload_deferred'));
    }

    public function test_an_unlisted_serial_is_refused_and_shown_to_the_owner_to_add(): void
    {
        $club = $this->club();

        $this->device('GET', '/iclock/cdata?SN=ZZZ123456&options=all&pushver=2.4.1&DeviceType=att')->assertNotFound();
        $this->device('GET', '/iclock/getrequest?SN=ZZZ123456')->assertNotFound();
        $this->device('GET', '/iclock/cdata')->assertNotFound();

        $this->assertSame(0, $this->asTenant($club, fn () => AccessDevice::count()), 'Never added by itself.');
        $this->assertSame(1, $this->events($club, 'unknown_device'));

        $this->actingAs($this->owner($club))->get(route('club.devices.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('knocking.0.serial', 'ZZZ123456')->where('knocking.0.attendance_terminal', true));
    }

    public function test_a_disabled_device_and_plain_http_are_refused(): void
    {
        $club = $this->club();
        $device = $this->pushDevice($club);

        $this->device('GET', self::HANDSHAKE, https: false)->assertForbidden();
        $this->assertSame(1, $this->events($club, 'insecure'));
        $this->assertNull($this->asTenant($club, fn () => $device->fresh()->last_seen_at), 'A refused call is not contact.');

        $this->asTenant($club, fn () => $device->update(['is_active' => false]));
        $this->device('GET', self::HANDSHAKE)->assertForbidden();
        $this->assertSame(1, $this->events($club, 'device_disabled'));
    }

    public function test_the_owner_adds_a_push_device_by_its_serial_and_sees_what_it_says(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $form = ['name' => 'بوابة المدخل', 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'direction' => 'in', 'purpose' => 'members'];

        $this->actingAs($owner)->post(route('club.devices.store'), $form)->assertSessionHasErrors('serial_number');
        $this->actingAs($owner)->post(route('club.devices.store'), $form + ['serial_number' => 'aje1260501144'])
            ->assertSessionHasNoErrors()->assertSessionMissing('device_token');
        $this->actingAs($owner)->post(route('club.devices.store'), $form + ['serial_number' => self::SN])->assertSessionHasErrors('serial_number');

        $this->device('GET', self::HANDSHAKE)->assertOk();
        $this->device('POST', '/iclock/cdata?SN='.self::SN.'&table=options', '~DeviceName=SpeedFace-V5L,FirmVer=Ver 8.0.4.3,UserCount=12,FaceCount=9,FaceFunOn=1,FingerFunOn=1')->assertOk();

        $this->actingAs($owner)->get(route('club.devices.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('devices.0.serial_number', self::SN)
                ->where('devices.0.online', true)
                ->where('devices.0.push.model', 'SpeedFace-V5L')
                ->where('devices.0.push.firmware', 'Ver 8.0.4.3')
                ->where('devices.0.push.users', 12)
                ->where('devices.0.push.faces', 9)
                ->where('devices.0.push.reads', ['الوجه', 'البصمة'])
                ->where('devices.0.push.attendance_terminal', true)
                ->where('knocking', []));
    }
}
