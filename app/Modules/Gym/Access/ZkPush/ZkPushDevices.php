<?php

namespace App\Modules\Gym\Access\ZkPush;

use App\Core\Tenancy\HomeGym;
use App\Core\Tenancy\TenantContext;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceEvent;

/**
 * Who a PUSH device is, and what is noted about it. A device names itself by its serial number only, so the serial is
 * looked up across the clubs (TenantContext::bypass, device code) among the devices listed with the ZKTeco PUSH driver;
 * the club is the device's own. A serial nobody listed is noted for the home gym, so its owner sees a new device
 * knocking and can add it — it is never added by itself.
 */
final class ZkPushDevices
{
    public const DRIVER = 'zkteco_push';

    /** The same event of the same device is noted once in this many minutes, so a retry every few seconds is one line. */
    public const QUIET_MINUTES = 10;

    public function __construct(private readonly TenantContext $tenants) {}

    public static function validSerial(string $serial): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9]{6,32}$/', $serial);
    }

    public function find(string $serial): ?AccessDevice
    {
        return $this->tenants->bypass(fn () => AccessDevice::where('driver', self::DRIVER)
            ->whereRaw('UPPER(serial_number) = ?', [strtoupper($serial)])
            ->first());
    }

    /**
     * Note an event in the device's club, or — for a serial no device is listed for — in the home gym's. Nothing is
     * noted when there is no club to note it in (several clubs on record and none named, as in development).
     *
     * @param  array<string, scalar|null>  $context  small facts only: never a body, a template or a photo
     */
    public function note(string $kind, ?AccessDevice $device, string $serial, ?string $ip, array $context = [], bool $quiet = true): void
    {
        $tenant = $device ? $this->tenants->bypass(fn () => $device->tenant()->first()) : HomeGym::tenant();
        if (! $tenant) {
            return;
        }

        $this->tenants->run($tenant, function () use ($kind, $device, $serial, $ip, $context, $quiet) {
            $recent = $quiet && DeviceEvent::where('kind', $kind)
                ->when($device, fn ($q) => $q->where('access_device_id', $device->id), fn ($q) => $q->whereNull('access_device_id')->where('serial_number', $serial))
                ->where('occurred_at', '>=', now()->subMinutes(self::QUIET_MINUTES))
                ->exists();
            if ($recent) {
                return;
            }

            DeviceEvent::create([
                'access_device_id' => $device?->id,
                'kind' => $kind,
                'level' => DeviceEvent::KINDS[$kind][0] ?? 'info',
                'serial_number' => mb_substr($serial, 0, 40),
                'ip' => $ip,
                'context' => $context ?: null,
                'occurred_at' => now(),
            ]);
        });
    }
}
