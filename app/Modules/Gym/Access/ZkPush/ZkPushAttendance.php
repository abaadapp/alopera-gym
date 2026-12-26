<?php

namespace App\Modules\Gym\Access\ZkPush;

use App\Models\User;
use App\Modules\Gym\Access\AccessControlService;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DevicePunch;
use App\Modules\Gym\Models\Member;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * What the system makes of a ZKTeco PUSH terminal's entry records (ATTLOG, docs/DEVICES.md). The device has already
 * let the person in or not by itself; the system keeps each record once and, by the person's number on the device
 * (linked like any fingerprint id, in gym_access_credentials), logs it where it belongs:
 *
 * - a member: a check-in at the time of the record, judged by her membership that day, as at reception;
 * - a staff member: an attendance punch at that time, on a device that admits staff — by her finger only; her face (a
 *   card, a code) only lets her through the door, kept as staff_door (owner's decision, 2026-12-10);
 * - a number linked to nobody: kept, and shown in the devices page to be linked;
 * - a record from before the device was listed in the system (its setup tests): kept, shown, nothing more.
 *
 * Nothing is sent to the device.
 */
final class ZkPushAttendance
{
    /** The credential type a person's number on the device is linked by. */
    public const CREDENTIAL = 'fingerprint';

    /** A record further ahead of the server's clock than this is a wrong clock on the device, not an entry. */
    private const FUTURE_MINUTES = 10;

    public function __construct(private readonly AccessControlService $access) {}

    /**
     * Keep and log the records of one upload, in the device's club (the tenant context is the device's). A record
     * already kept is passed over.
     *
     * @param  list<array{pin: string, at: CarbonImmutable, status: ?int, verify: ?int}>  $records
     * @return array{new: int, repeated: int}
     */
    public function receive(AccessDevice $device, array $records): array
    {
        $new = 0;
        foreach ($records as $record) {
            if ($this->keep($device, $record)) {
                $new++;
            }
        }

        return ['new' => $new, 'repeated' => count($records) - $new];
    }

    /** One record, kept and logged together: a record sent again, or a failure half way, leaves nothing half done. */
    private function keep(AccessDevice $device, array $record): bool
    {
        $at = $record['at']->setTimezone(config('app.timezone'));

        try {
            return DB::transaction(function () use ($device, $record, $at) {
                $punch = DevicePunch::create([
                    'access_device_id' => $device->id,
                    'pin' => $record['pin'],
                    'punched_at' => $at,
                    'status' => $record['status'],
                    'verify' => $record['verify'],
                    'outcome' => 'unlinked',
                ]);
                $punch->forceFill($this->log($device, $record['pin'], $at, DevicePunch::method($record['verify']), $record['verify']))->save();

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /** @return array<string, mixed> what the punch row records of it */
    private function log(AccessDevice $device, string $pin, CarbonImmutable $at, string $method, ?int $verify): array
    {
        if ($at->gt(now()->addMinutes(self::FUTURE_MINUTES))) {
            return ['outcome' => 'bad_time'];
        }
        if ($device->created_at && $at->lt($device->created_at)) {
            return ['outcome' => 'before_listing'];
        }

        $holder = $this->holder($pin);
        if ($holder instanceof Employee || $holder instanceof User) {
            $type = $holder instanceof Employee ? 'employee' : 'user';
            if (! $device->acceptsStaff()) {
                return ['outcome' => 'not_for_staff', 'holder_type' => $type, 'holder_id' => $holder->id];
            }
            // The owner keeps no hours: however she is read, the door only lets her through (owner's decision, 2026-12-26).
            if (! in_array($verify, DevicePunch::ATTENDANCE_VERIFY, true) || ($holder instanceof User && $holder->isOwner())) {
                return ['outcome' => 'staff_door', 'holder_type' => $type, 'holder_id' => $holder->id];
            }
            $punch = $this->access->staffPunch($holder, $device, $method, $at);

            return ['outcome' => 'staff', 'holder_type' => $type, 'holder_id' => $holder->id, 'staff_attendance_id' => $punch->id];
        }
        if ($holder instanceof Member) {
            [, $checkIn] = $this->access->recordEntry($holder, $method, $device, AccessControlService::mask($pin), $at);

            return ['outcome' => 'member', 'holder_type' => 'member', 'holder_id' => $holder->id, 'check_in_id' => $checkIn->id];
        }

        return ['outcome' => 'unlinked'];
    }

    /** The person whose number on the device this is: a fingerprint id in the credentials, as any reader's. */
    private function holder(string $pin): Member|User|Employee|null
    {
        return $this->access->resolve(self::CREDENTIAL, $pin);
    }
}
