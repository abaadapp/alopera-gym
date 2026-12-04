<?php

namespace App\Modules\Gym\Access\ZkPush;

use Carbon\CarbonImmutable;

/**
 * The text a ZKTeco PUSH terminal (ADMS / "Cloud Server") speaks, as the club's SpeedFace-V5L sends it:
 * `GET /iclock/cdata?SN=…&options=all&pushver=2.4.1&DeviceType=att&PushOptionsFlag=1`, then
 * `POST /iclock/cdata?SN=…&table=options`, then `GET /iclock/getrequest?SN=…` every few seconds (docs/DEVICES.md).
 *
 * Phase 1 reads the device and nothing more. The handshake asks it to upload no records (TransFlag all off), the
 * system never answers getrequest with a command, and of what the device sends only its own description is kept.
 */
final class ZkPushProtocol
{
    /** The protocol version the server answers with: the one this device speaks (pushver=2.4.1, DeviceType=att). */
    public const SERVER_VERSION = '2.4.1';

    /** Seconds between the device's getrequest calls, and before it retries after an error. */
    public const DELAY = 30;

    public const ERROR_DELAY = 60;

    /** Uploads that are pictures or templates of a face, a finger or a palm: never kept, acknowledged so they stop. */
    public const BIOMETRIC_TABLES = ['BIODATA', 'BIOPHOTO', 'FINGERTMP', 'FACE', 'FVEIN', 'USERPIC', 'ATTPHOTO', 'PALM'];

    /** What the server would like the device to describe in `table=options`. */
    private const WANTED_OPTIONS = 'FingerFunOn,FaceFunOn,PvFunOn,MultiBioDataSupport,MultiBioPhotoSupport,BioPhotoFun,BioDataFun,VisilightFun';

    /** A device setting whose value is a secret (its comm key, an admin password): never stored. */
    private const SECRET = '/pass|pwd|key|secret|token|comm/i';

    /**
     * The handshake answer: the stamps say nothing was received yet, and TransFlag turns every upload off — no
     * attendance records, no user changes, no templates, no photos — until phase 2 accepts them.
     */
    public static function handshake(string $serial, string $timezone): string
    {
        $offset = intdiv(CarbonImmutable::now($timezone)->utcOffset(), 60);

        return implode("\n", [
            'GET OPTION FROM: '.$serial,
            'ATTLOGStamp=None',
            'OPERLOGStamp=None',
            'ATTPHOTOStamp=None',
            'ErrorDelay='.self::ERROR_DELAY,
            'Delay='.self::DELAY,
            'TransTimes=00:00;14:05',
            'TransInterval=1',
            'TransFlag=0000000000',
            'TimeZone='.$offset,
            'Realtime=1',
            'Encrypt=None',
            'ServerVer='.self::SERVER_VERSION,
            'PushProtocolVer='.self::SERVER_VERSION,
            'PushOptionsFlag=1',
            'PushOptions='.self::WANTED_OPTIONS,
        ])."\n";
    }

    /**
     * The device's own description (`table=options`): `key=value` pairs separated by commas, tabs or lines. Only
     * plain settings are kept — short keys and values, at most 100 of them — and never a secret.
     *
     * @return array<string, string>
     */
    public static function options(string $body): array
    {
        $kept = [];
        foreach (preg_split('/[\r\n\t,]+/', $body) ?: [] as $pair) {
            if (! str_contains($pair, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $pair, 2));
            if (! preg_match('/^~?[A-Za-z][A-Za-z0-9_.]{0,39}$/', $key) || preg_match(self::SECRET, $key)) {
                continue;
            }
            $kept[$key] = mb_substr(preg_replace('/[^\P{C}]/u', '', $value) ?? '', 0, 120);
            if (count($kept) >= 100) {
                break;
            }
        }
        ksort($kept);

        return $kept;
    }

    /**
     * `INFO` on getrequest, comma separated. Its first five places are firmware, users, fingerprints, attendance
     * records and the device's own address; the rest are kept as they came.
     *
     * @return array<string, string>|null
     */
    public static function info(?string $info): ?array
    {
        if ($info === null || trim($info) === '') {
            return null;
        }
        $parts = array_map(fn ($p) => mb_substr(trim((string) $p), 0, 60), explode(',', $info));
        $named = ['firmware', 'users', 'fingerprints', 'records', 'device_ip'];
        $out = [];
        foreach (array_slice($parts, 0, 12) as $i => $value) {
            $out[$named[$i] ?? 'field_'.($i + 1)] = $value;
        }

        return $out;
    }

    /** The firmware the device reports, from INFO or from its options. */
    public static function firmware(array $info, array $options): ?string
    {
        foreach ([$info['firmware'] ?? null, $options['FirmVer'] ?? null, $options['~FirmVer'] ?? null, $options['FWVersion'] ?? null] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    public static function isBiometric(string $table): bool
    {
        return in_array(strtoupper($table), self::BIOMETRIC_TABLES, true);
    }
}
