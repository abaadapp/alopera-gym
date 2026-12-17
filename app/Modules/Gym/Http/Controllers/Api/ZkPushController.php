<?php

namespace App\Modules\Gym\Http\Controllers\Api;

use App\Core\Tenancy\HomeGym;
use App\Core\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Modules\Gym\Access\ZkPush\ZkPushAttendance;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Access\ZkPush\ZkPushDevices;
use App\Modules\Gym\Access\ZkPush\ZkPushProtocol;
use App\Modules\Gym\Models\AccessDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ZKTeco PUSH (ADMS / Cloud Server, docs/DEVICES.md): the device listed in the panel by its serial number shakes
 * hands, describes itself, keeps in touch and sends its entry records; the panel shows it online with its firmware,
 * model and counts, and its records as members' entries and staff attendance (ZkPushAttendance).
 *
 * Commands: getrequest is answered with the next command reception queued — add a member, open the screen for their
 * face or finger (ZkPushCommands, DeviceCommand::KINDS: never a delete) — and devicecmd brings the device's report on
 * it. Of what it uploads, its own description and its entry records are kept: fingerprint and face data are dropped
 * unread, and other logs are refused (they stay on the device).
 *
 * Every path: a serial listed for an active device of the gym, over HTTPS, with a body of bounded size.
 */
final class ZkPushController
{
    /** The device is written to at most this often while nothing about it changes. */
    private const TOUCH_SECONDS = 30;

    public function __construct(private readonly ZkPushDevices $devices, private readonly TenantContext $tenants, private readonly ZkPushCommands $commands, private readonly ZkPushAttendance $attendance) {}

    public function __invoke(Request $request, string $path): Response
    {
        $serial = (string) $request->query('SN', '');
        $ip = $request->ip();
        if (! ZkPushDevices::validSerial($serial)) {
            return $this->text('Unknown device', 404);
        }

        $device = $this->devices->find($serial);
        if (! $device) {
            $this->devices->note('unknown_device', null, $serial, $ip, [
                'pushver' => $this->short($request->query('pushver')),
                'device_type' => $this->short($request->query('DeviceType')),
            ]);

            return $this->text('Unknown device', 404);
        }
        if (! $device->is_active) {
            $this->devices->note('device_disabled', $device, $serial, $ip);

            return $this->text('Device disabled', 403);
        }
        $tenant = Tenant::find($device->tenant_id);
        if (! $tenant || ! HomeGym::allows($tenant->id)) {
            return $this->text('Club unavailable', 403);
        }
        if (config('services.zk_push.require_https', true) && ! $request->secure()) {
            $this->devices->note('insecure', $device, $serial, $ip);

            return $this->text('HTTPS required', 403);
        }
        $body = $request->getContent();
        if (strlen($body) > (int) config('services.zk_push.max_body_bytes', 2 * 1024 * 1024)) {
            $this->devices->note('too_large', $device, $serial, $ip, ['bytes' => strlen($body)]);

            return $this->text('Too large', 413);
        }

        return $this->tenants->run($tenant, function () use ($request, $path, $device, $serial, $ip, $body) {
            $this->touch($device, $serial, $ip);

            return match (true) {
                $path === 'cdata' && $request->isMethod('GET') => $this->handshake($request, $device, $serial),
                $path === 'cdata' => $this->upload($request, $device, $serial, $ip, $body),
                $path === 'getrequest' => $this->poll($request, $device, $serial, $ip),
                $path === 'devicecmd' && $request->isMethod('POST') => $this->reported($device, $serial, $ip, $body),
                $path === 'ping' => $this->text('OK'),
                default => $this->unexpected($request, $path, $device, $serial, $ip),
            };
        });
    }

    /** `GET cdata?options=all…`: what the device is, and the options it is to work by (no uploads for now). */
    private function handshake(Request $request, AccessDevice $device, string $serial): Response
    {
        $this->remember($device, [
            'pushver' => $this->short($request->query('pushver')),
            'device_type' => $this->short($request->query('DeviceType')),
            'language' => $this->short($request->query('language')),
            'agent' => $this->short($request->userAgent()),
            'handshake_at' => now()->toIso8601String(),
            // What it was told to upload: a device that shook hands before a change keeps the old settings until the next.
            'trans_flag' => ZkPushProtocol::TRANS_FLAG,
        ]);
        $this->commands->handshook($device, $serial, (string) $request->ip());

        return $this->text(ZkPushProtocol::handshake(strtoupper($serial), $this->tenants->require()->timezone ?: (string) config('app.timezone')));
    }

    /** `POST cdata?table=…`: its own description and entry records are kept; biometric data is dropped; other logs wait. */
    private function upload(Request $request, AccessDevice $device, string $serial, string $ip, string $body): Response
    {
        // The SpeedFace-V5L sends its finger and face templates as `cdata?type=BioData`, with no `table`: unanswered with
        // OK it sends them again and again (38,000 times a day, 2026-12-12) until its link stalls (2026-12-14).
        $table = strtoupper($this->short($request->query('table')) ?? $this->short($request->query('type')) ?? '');

        if ($table === 'OPTIONS') {
            $options = ZkPushProtocol::options($body);
            $before = $device->settings['push']['options'] ?? null;
            $this->remember($device, ['options' => $options, 'options_at' => now()->toIso8601String()]);
            if ($before !== $options) {
                $this->devices->note('details', $device, $serial, $ip, ['settings' => count($options)]);
            }
            $this->fillIdentity($device, $options);

            return $this->text('OK');
        }

        if ($table === 'ATTLOG') {
            return $this->attendance($device, $serial, $ip, $body);
        }

        if (ZkPushProtocol::isBiometric($table)) {
            // Read only to be counted: the body is not parsed, stored or logged.
            $this->devices->note('biometric_discarded', $device, $serial, $ip, ['table' => $table, 'bytes' => strlen($body)]);

            return $this->text('OK');
        }

        // Operation logs, user lists: not taken. Not acknowledged, so the device keeps them.
        $this->devices->note('upload_deferred', $device, $serial, $ip, ['table' => $table ?: null]);

        return $this->text('Not accepted yet', 503);
    }

    /**
     * `POST cdata?table=ATTLOG`: entry records, kept once each and logged as entries or attendance. The answer counts
     * the lines read, so the device moves past them; a line that is no record is noted and passed over with them.
     */
    private function attendance(AccessDevice $device, string $serial, string $ip, string $body): Response
    {
        $parsed = ZkPushProtocol::attendance($body, $this->tenants->require()->timezone ?: (string) config('app.timezone'));
        $received = $this->attendance->receive($device, $parsed['records']);

        if ($received['new'] > 0) {
            $this->devices->note('records_received', $device, $serial, $ip, ['records' => $received['new']]);
        }
        if ($parsed['skipped'] > 0) {
            $this->devices->note('records_skipped', $device, $serial, $ip, ['lines' => $parsed['skipped']]);
        }

        return $this->text('OK: '.(count($parsed['records']) + $parsed['skipped']));
    }

    /** `GET getrequest`: keeping in touch, sometimes with INFO (firmware and counts); the next command, if one waits. */
    private function poll(Request $request, AccessDevice $device, string $serial, string $ip): Response
    {
        if ($info = ZkPushProtocol::info($this->short($request->query('INFO'), 400))) {
            $this->remember($device, ['info' => $info, 'info_at' => now()->toIso8601String()]);
        }
        $this->checkFirmware($device, $serial, $ip);

        return $this->text($this->commands->next($device, $serial, $ip) ?? 'OK');
    }

    /** `POST devicecmd`: the device's report on the commands it ran. */
    private function reported(AccessDevice $device, string $serial, string $ip, string $body): Response
    {
        $this->commands->report($device, ZkPushProtocol::results($body), $serial, $ip);

        return $this->text('OK');
    }

    private function unexpected(Request $request, string $path, AccessDevice $device, string $serial, string $ip): Response
    {
        $this->devices->note('unexpected', $device, $serial, $ip, ['path' => mb_substr($path, 0, 40), 'method' => $request->method()]);

        return $this->text('Not found', 404);
    }

    /** Last contact and address, written at most every TOUCH_SECONDS; back online and a new address are noted. */
    private function touch(AccessDevice $device, string $serial, ?string $ip): void
    {
        $wasOnline = $device->isOnline();
        $previousIp = $device->last_ip;
        $stale = ! $device->last_seen_at || $device->last_seen_at->lt(now()->subSeconds(self::TOUCH_SECONDS));

        if ($stale || $previousIp !== $ip) {
            $device->forceFill(['last_seen_at' => now(), 'last_ip' => $ip])->saveQuietly();
        }
        if (! $wasOnline) {
            $this->devices->note('connected', $device, $serial, $ip);
        }
        if ($previousIp !== null && $ip !== null && $previousIp !== $ip) {
            $this->devices->note('ip_changed', $device, $serial, $ip, ['from' => $previousIp, 'to' => $ip], quiet: false);
        }
    }

    private function checkFirmware(AccessDevice $device, string $serial, string $ip): void
    {
        $push = $device->settings['push'] ?? [];
        $firmware = ZkPushProtocol::firmware($push['info'] ?? [], $push['options'] ?? []);
        if ($firmware === null || $firmware === ($push['firmware'] ?? null)) {
            return;
        }
        if (isset($push['firmware'])) {
            $this->devices->note('firmware_changed', $device, $serial, $ip, ['from' => $push['firmware'], 'to' => $firmware], quiet: false);
        }
        $this->remember($device, ['firmware' => $firmware]);
    }

    /** The maker and model, from what the device says, where the panel left them empty. */
    private function fillIdentity(AccessDevice $device, array $options): void
    {
        $model = $options['~DeviceName'] ?? $options['DeviceName'] ?? null;
        $fill = array_filter([
            'vendor' => $device->vendor ? null : 'ZKTeco',
            'model' => $device->model || ! $model ? null : mb_substr($model, 0, 80),
        ]);
        if ($fill) {
            $device->forceFill($fill)->saveQuietly();
        }
        $this->checkFirmware($device, (string) $device->serial_number, (string) $device->last_ip);
    }

    /** Merge into the device's `settings.push`, written only when something changed. */
    private function remember(AccessDevice $device, array $values): void
    {
        $settings = $device->settings ?? [];
        $push = array_merge($settings['push'] ?? [], array_filter($values, fn ($v) => $v !== null));
        if ($push !== ($settings['push'] ?? [])) {
            $device->forceFill(['settings' => ['push' => $push] + $settings])->saveQuietly();
        }
    }

    private function short(mixed $value, int $max = 60): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, $max) : null;
    }

    private function text(string $body, int $status = 200): Response
    {
        return response($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
