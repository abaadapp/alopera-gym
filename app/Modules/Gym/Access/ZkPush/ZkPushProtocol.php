<?php

namespace App\Modules\Gym\Access\ZkPush;

use Carbon\CarbonImmutable;

/**
 * The text a ZKTeco PUSH terminal (ADMS / "Cloud Server") speaks, as the club's SpeedFace-V5L sends it:
 * `GET /iclock/cdata?SN=…&options=all&pushver=2.4.1&DeviceType=att&PushOptionsFlag=1`, then
 * `POST /iclock/cdata?SN=…&table=options`, then `GET /iclock/getrequest?SN=…` every few seconds (docs/DEVICES.md).
 *
 * The handshake asks for its entry records and nothing else (TransFlag: attendance only, as each happens); of what
 * the device sends, its own description and its entry records are kept. getrequest is answered with the commands of
 * DeviceCommand::KINDS only — put a member on the device, open its screen for a face or a finger — built here from the
 * kind, so no other command (a delete above all) can reach the device.
 */
final class ZkPushProtocol
{
    /** The protocol version the server answers with: the one this device speaks (pushver=2.4.1, DeviceType=att). */
    public const SERVER_VERSION = '2.4.1';

    /**
     * Seconds between the device's getrequest calls, and before it retries after an error. Short, so the screen opens
     * within seconds of reception pressing the button; the device reads it at its next handshake.
     */
    public const DELAY = 5;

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

    /** A user number on the device: digits only, as an attendance terminal keeps it. */
    public const PIN = '/^[1-9][0-9]{0,8}\z/';

    /**
     * The device's own commands: CHECK asks it to take the server's settings again (as at its handshake); REBOOT
     * restarts it, as switching it off and on would — users, prints, faces and records stay on it.
     */
    public const DEVICE_COMMANDS = ['refresh' => 'CHECK', 'reboot' => 'REBOOT'];

    /**
     * «حذف من الجهاز» (2026-12-08) deletes one user by number, and only from here up: the numbers the system gives
     * (members 100000+, staff 800000+ and 900000+). The device's own users (its admin is 1) can never be deleted.
     */
    public const REMOVABLE_FROM = 100000;

    /** The finger the device asks for first (ZKTeco numbering: 6 is the right index finger). */
    public const FINGER = 6;

    /** ENROLL_BIO's type for a visible-light face, the SpeedFace's camera. */
    public const FACE_TYPE = 9;

    /**
     * The wire line of a command, `C:<id>:<command>`, fields separated by tabs. An enrollment never overwrites a print
     * the device already holds (OVERWRITE=0) and gives the person three tries; «إعادة تعيين البصمة» ($overwrite) writes
     * the new face or finger over the old one (OVERWRITE=1, not yet tried on the club's device: docs/DEVICES.md).
     *
     * The user line is the attendance protocol's documented form; ENROLL_BIO (face) and ENROLL_FP (finger) were
     * confirmed on the club's SpeedFace-V5L on 2026-12-05. Suspend sends the same user with a secret password and a
     * verification mode that needs it (self::suspended); resume sends them as added. Which mode the firmware honours is
     * what the device test shows: the setting changes on the server, without a deploy.
     *
     * «حذف من الجهاز» (remove) deletes the one user by number (DATA DELETE USERINFO PIN=…), never below REMOVABLE_FROM;
     * no other delete, and no clear, can be built.
     */
    public static function command(int $id, string $kind, string $pin, string $name = '', bool $overwrite = false): string
    {
        if (isset(self::DEVICE_COMMANDS[$kind])) {
            return 'C:'.$id.':'.self::DEVICE_COMMANDS[$kind];
        }
        if (! preg_match(self::PIN, $pin)) {
            throw new \InvalidArgumentException('Not a device user number.');
        }

        $body = match ($kind) {
            'user' => 'DATA UPDATE USERINFO '.self::fields(self::user($pin, $name)),
            // The same user, kept with their prints, who can no longer get in by face or finger (self::suspended).
            'suspend' => 'DATA UPDATE USERINFO '.self::fields(array_merge(self::user($pin, $name), self::suspended())),
            // The user as the add sends them: their own verification again, no password.
            'resume' => 'DATA UPDATE USERINFO '.self::fields(self::user($pin, $name)),
            'enroll_face' => 'ENROLL_BIO '.self::fields(['TYPE' => (string) self::FACE_TYPE, 'NO' => '0', 'PIN' => $pin, 'RETRY' => '3', 'OVERWRITE' => $overwrite ? '1' : '0']),
            'enroll_finger' => 'ENROLL_FP '.self::fields(['PIN' => $pin, 'FID' => (string) self::FINGER, 'RETRY' => '3', 'OVERWRITE' => $overwrite ? '1' : '0']),
            'remove' => (int) $pin >= self::REMOVABLE_FROM
                ? 'DATA DELETE USERINFO '.self::fields(['PIN' => $pin])
                : throw new \InvalidArgumentException('Not a number the system gave.'),
            default => throw new \InvalidArgumentException('Not a command the system sends.'),
        };

        return 'C:'.$id.':'.$body;
    }

    /**
     * What the device reports on `POST devicecmd`: a line per command, `ID=<id>&Return=<code>&CMD=<name>`. A line
     * without a numeric ID and Return, or naming a field twice, is skipped.
     *
     * @return array<int, int> command id => return code
     */
    public static function results(string $body): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $fields = [];
            foreach (explode('&', trim($line)) as $pair) {
                if (! str_contains($pair, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $pair, 2);
                if (array_key_exists($key, $fields)) {
                    continue 2;
                }
                $fields[$key] = trim($value);
            }
            if (preg_match('/^\d{1,18}$/', $fields['ID'] ?? '') && preg_match('/^-?\d{1,9}$/', $fields['Return'] ?? '')) {
                $out[(int) $fields['ID']] = (int) $fields['Return'];
            }
            if (count($out) >= 50) {
                break;
            }
        }

        return $out;
    }

    /**
     * What a suspended user is given (config services.zk_push.suspend): a password of 8 random digits that is never
     * kept or shown, and a verification mode that asks for it, so a face or a finger alone opens nothing; a group or a
     * time-zone string where set. A value that is not a plain number of the right shape is not sent.
     *
     * A validity window (StartDatetime/EndDatetime) was tried first on 2026-12-05: the club's device answered Return=0
     * and let the member in, so it is not used.
     *
     * @return array<string, string>
     */
    private static function suspended(): array
    {
        $config = (array) config('services.zk_push.suspend', []);
        $fields = ['Passwd' => (string) random_int(10000000, 99999999)];
        if (preg_match('/^-?\d{1,2}$/', (string) ($config['verify'] ?? ''))) {
            $fields['Verify'] = (string) $config['verify'];
        }
        if (preg_match('/^\d{1,2}$/', (string) ($config['group'] ?? ''))) {
            $fields['Grp'] = (string) $config['group'];
        }
        if (preg_match('/^\d{16}$/', (string) ($config['tz'] ?? ''))) {
            $fields['TZ'] = (string) $config['tz'];
        }

        return $fields;
    }

    /** @return array<string, string> the user's fields as the attendance protocol puts them, the same on every command */
    private static function user(string $pin, string $name): array
    {
        return ['PIN' => $pin, 'Name' => self::name($name), 'Pri' => '0', 'Passwd' => '', 'Card' => '', 'Grp' => '1', 'TZ' => '0000000100000000', 'Verify' => '-1'];
    }

    /** @param  array<string, string>  $fields */
    private static function fields(array $fields): string
    {
        return implode("\t", array_map(fn ($k, $v) => $k.'='.$v, array_keys($fields), $fields));
    }

    /** A name as the device's screen can hold it: one line, no tabs, at most 24 letters. */
    private static function name(string $name): string
    {
        return mb_substr(trim(preg_replace('/[\p{C}=&]+/u', ' ', $name) ?? ''), 0, 24);
    }

    public static function isBiometric(string $table): bool
    {
        return in_array(strtoupper($table), self::BIOMETRIC_TABLES, true);
    }
}
