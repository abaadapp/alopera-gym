<?php

namespace App\Modules\Gym\Access\Drivers;

use App\Modules\Gym\Models\AccessDevice;

/**
 * The drivers the system has: the generic protocol, which any device — or a bridge next to it — can speak, and ZKTeco
 * PUSH (ADMS / Cloud Server), known from the club's own SpeedFace-V5L. No other maker's protocol is assumed to work
 * before it is known and tested on its hardware.
 *
 * `driver` reads a typed reading for the panel's simulation. A PUSH device does not use the generic endpoints: it calls
 * /iclock/* by itself (ZkPushController) and is known by its serial number, not by a token.
 */
final class DeviceDrivers
{
    /** @var array<string, array{label: string, transport: string, description: string, driver: class-string<DeviceDriver>}> */
    public const ALL = [
        'generic_json' => [
            'label' => 'البروتوكول العام للنظام',
            'transport' => 'HTTPS · JSON · Bearer token',
            'description' => 'الجهاز أو برنامج ربط صغير بجانبه يرسل ما قرأه، ويتلقى قرار السماح أو الرفض. يعمل مع أي جهاز يدعم إرسال طلبات HTTP أو يمكن ربطه بجسر.',
            'driver' => GenericJsonDriver::class,
        ],
        'zkteco_push' => [
            'label' => 'ZKTeco — ADMS (Cloud Server)',
            'transport' => 'HTTPS · ZKTeco PUSH · الرقم التسلسلي',
            'description' => 'أجهزة ZKTeco مثل SpeedFace-V5L تتصل بالنظام بنفسها عبر الإنترنت. يكفي إدخال الرقم التسلسلي هنا وعنوان النظام في إعدادات الجهاز.',
            'driver' => GenericJsonDriver::class,
        ],
    ];

    public static function isPush(string $driver): bool
    {
        return $driver === 'zkteco_push';
    }

    public static function for(AccessDevice $device): DeviceDriver
    {
        return app(self::ALL[$device->driver]['driver'] ?? GenericJsonDriver::class);
    }

    /** @return list<array{key: string, label: string, transport: string, description: string}> */
    public static function catalog(): array
    {
        return collect(self::ALL)->map(fn (array $d, string $key) => ['key' => $key] + collect($d)->except('driver')->all())->values()->all();
    }
}
