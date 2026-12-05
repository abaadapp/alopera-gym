<?php

namespace App\Modules\Gym\Access\ZkPush;

use Carbon\CarbonImmutable;

/**
 * The text a ZKTeco PUSH terminal (ADMS / "Cloud Server") speaks, as the club's SpeedFace-V5L sends it:
 * `GET /iclock/cdata?SN=…&options=all&pushver=2.4.1&DeviceType=att&PushOptionsFlag=1`, then
 * `POST /iclock/cdata?SN=…&table=options`, then `GET /iclock/getrequest?SN=…` every few seconds (docs/DEVICES.md).
 *
 * The system reads the device and sends it nothing. The handshake asks for its entry records and nothing else
 * (TransFlag: attendance only, as each happens), getrequest is never answered with a command, and of what the device
 * sends only its own description and its entry records are kept.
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
     * Uploads the device is asked for, by place: entry records (ATTLOG) only. Operation logs, user changes,
     * fingerprints, faces and photos stay off.
     */
    public const TRANS_FLAG = '1000000000';

    /**
     * The handshake answer: the stamp says no record was received yet, so the device sends the records it keeps from
     * the first (each is kept once), then each new one as it happens (Realtime).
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
            'TransFlag='.self::TRANS_FLAG,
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

    /**
     * Entry records (`table=ATTLOG`), one per line, tab separated: the person's number on the device, the time on
     * the device's clock (the club's timezone, which the handshake gives it), its punch state and how it read the
     * person; further fields (work code, mask, temperature) are not kept. A line that is not such a record is skipped
     * and counted.
     *
     * @return array{records: list<array{pin: string, at: CarbonImmutable, status: ?int, verify: ?int}>, skipped: int}
     */
    public static function attendance(string $body, string $timezone): array
    {
        $records = [];
        $skipped = 0;
        foreach (preg_split('/\r\n|\n|\r/', $body) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $fields = array_map('trim', explode("\t", $line));
            $pin = $fields[0] ?? '';
            $time = $fields[1] ?? '';
            if (! preg_match('/^[A-Za-z0-9]{1,32}$/', $pin) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $time)) {
                $skipped++;

                continue;
            }
            try {
                $at = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $time, $timezone);
            } catch (\Throwable) {
                $at = false;
            }
            if (! $at || $at->format('Y-m-d H:i:s') !== $time) {
                $skipped++;

                continue;
            }
            $number = fn (?string $v) => $v !== null && ctype_digit($v) && strlen($v) <= 5 ? (int) $v : null;
            $records[] = ['pin' => $pin, 'at' => $at, 'status' => $number($fields[2] ?? null), 'verify' => $number($fields[3] ?? null)];
        }

        return ['records' => $records, 'skipped' => $skipped];
    }

    public static function isBiometric(string $table): bool
    {
        return in_array(strtoupper($table), self::BIOMETRIC_TABLES, true);
    }
}
