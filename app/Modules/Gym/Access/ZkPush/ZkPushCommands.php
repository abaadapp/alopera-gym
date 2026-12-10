<?php

namespace App\Modules\Gym\Access\ZkPush;

use App\Core\Support\BusinessRuleException;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\DevicePunch;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The commands a ZKTeco PUSH device is sent (phase 2, docs/DEVICES.md): reception presses «تسجيل على الجهاز» for a new
 * member, and the device is told to add the member, then to open its screen for the face, then for a finger. One is
 * out at a time; each waits for the device's report (devicecmd) or its time (DeviceCommand::WAIT_SECONDS). When the
 * face and the finger are both reported taken, the member is enrolled (تفعيل المشترك) by the one who pressed.
 *
 * Runs in the device's club (the controller's tenant context). The only delete is «حذف من الجهاز» (remove, 2026-12-08):
 * one person by a number the system gave them, never a number linked by hand, never the device's own users.
 */
final class ZkPushCommands
{
    /** A member's number on the device sits above this, clear of the users the device held before the system. */
    public const PIN_BASE = 100000;

    /** A staff member's number on the device: this plus her account's id, clear of the members' numbers (2026-12-05). */
    public const STAFF_PIN_BASE = 900000;

    /**
     * A staff member's number on the device since 2026-12-08: 800000 plus her employee file's id. Numbers given before
     * (900000 plus her account's id, or linked by hand) stay hers.
     */
    public const EMPLOYEE_PIN_BASE = 800000;

    public function __construct(private readonly ZkPushDevices $devices) {}

    /** The devices a member can be enrolled on: the club's active ZKTeco PUSH devices for members. */
    public static function devicesFor(Member $member): Collection
    {
        return AccessDevice::where('driver', ZkPushDevices::DRIVER)->where('is_active', true)
            ->whereIn('purpose', ['members', 'both'])
            ->when($member->branch_id, fn ($q) => $q->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $member->branch_id)))
            ->orderBy('id')->get();
    }

    /**
     * The member's user number on the device: the fingerprint number already on their file, or PIN_BASE plus their
     * member number (M-00012 → 100012).
     */
    public static function pinFor(Member $member): string
    {
        if (($known = self::devicePin($member)) !== null) {
            return $known;
        }
        $number = (int) preg_replace('/\D/', '', (string) $member->member_no);
        if ($number < 1) {
            throw new BusinessRuleException('device.no_member_number', 'لا يوجد رقم عضوية لهذا المشترك.');
        }

        return (string) (self::PIN_BASE + $number);
    }

    /**
     * Queue the member's enrollment on the device: add them, take the face, take a finger. Refused without a paid
     * membership, while one is still open for them, or when their device number belongs to someone else.
     *
     * @return Collection<int, DeviceCommand>
     */
    public function enroll(AccessDevice $device, Member $member, ?User $by): Collection
    {
        self::takesCommands($device);
        if (! $member->hasPaidMembership()) {
            throw new BusinessRuleException('device.no_membership', Member::NO_MEMBERSHIP_TO_ENROLL);
        }

        return $this->queueEnrollment($device, 'member', $member->id, fn () => self::pinFor($member), $by, 'تسجيل هذا المشترك على الجهاز جارٍ الآن.');
    }

    /**
     * A staff member's enrollment (owner's decisions, 2026-12-05 and 2026-12-08): the same three commands for her
     * employee file, with or without a sign-in account, so her punches become her attendance (ZkPushAttendance).
     *
     * @return Collection<int, DeviceCommand>
     */
    public function enrollStaff(AccessDevice $device, Employee $employee, ?User $by): Collection
    {
        // A number the club linked by hand is a device user made on the device (perhaps with a card, a password or
        // admin rights): only her face and finger are taken, the user itself is never rewritten.
        $known = self::staffDevicePin($employee);
        $kinds = $known !== null && ! in_array($known, self::systemPins($employee), true) ? ['enroll_face', 'enroll_finger'] : DeviceCommand::ENROLLMENT;

        return $this->queueEnrollment($device, 'employee', $employee->id, fn () => self::staffPinFor($employee), $by, 'تسجيل هذا الموظف على الجهاز جارٍ الآن.', $kinds, false, $employee->user_id);
    }

    /** @return list<string> the numbers the system itself gives her: by her file, or (before 2026-12-08) by her account */
    private static function systemPins(Employee $employee): array
    {
        return array_values(array_filter([
            (string) (self::EMPLOYEE_PIN_BASE + $employee->id),
            $employee->user_id ? (string) (self::STAFF_PIN_BASE + $employee->user_id) : null,
        ]));
    }

    /** Refused for a device that is not a PUSH device or is switched off in the system. */
    private static function takesCommands(AccessDevice $device): void
    {
        if ($device->driver !== ZkPushDevices::DRIVER || ! $device->is_active) {
            throw new BusinessRuleException('device.no_commands', 'هذا الجهاز لا يستقبل أوامر من النظام.');
        }
    }

    /**
     * Add, face, finger for a holder (a member, or a staff member's account): refused while one is still open for them,
     * or when their device number belongs to someone else.
     *
     * @param  'member'|'user'  $holderType
     * @param  callable(): string  $pin
     * @param  list<string>  $kinds  the commands of this round, in order
     * @return Collection<int, DeviceCommand>
     */
    private function queueEnrollment(AccessDevice $device, string $holderType, int $holderId, callable $pin, ?User $by, string $running, array $kinds = DeviceCommand::ENROLLMENT, bool $overwrite = false, ?int $accountId = null): Collection
    {
        self::takesCommands($device);
        $column = $holderType === 'member' ? 'member_id' : 'employee_id';

        return DB::transaction(function () use ($device, $holderType, $holderId, $pin, $by, $running, $column, $kinds, $overwrite, $accountId) {
            AccessDevice::whereKey($device->id)->lockForUpdate()->first();
            // The person's row too, as a removal locks it: an enrollment and a removal never overlap.
            ($holderType === 'member' ? Member::query() : Employee::query())->whereKey($holderId)->lockForUpdate()->first();
            if (DeviceCommand::where('access_device_id', $device->id)->where($column, $holderId)->whereIn('kind', DeviceCommand::ENROLLMENT)->whereIn('status', DeviceCommand::OPEN)->exists()) {
                throw new BusinessRuleException('device.enrollment_running', $running);
            }
            self::refuseWhileRemoving($column, $holderId);

            $pin = $pin();
            $holder = AccessCredential::where('type', 'fingerprint')->where('identifier', $pin)->first();
            // Hers: linked to her (member or employee file), or to her own account (a number given before 2026-12-08).
            $hers = $holder && (($holder->holder_type === $holderType && (int) $holder->holder_id === $holderId)
                || ($accountId !== null && $holder->holder_type === 'user' && (int) $holder->holder_id === $accountId));
            if ($holder && ! $hers) {
                throw new BusinessRuleException('device.pin_taken', 'رقم الجهاز '.$pin.' مسجّل لشخص آخر في النظام.');
            }
            $holder ??= AccessCredential::create(['holder_type' => $holderType, 'holder_id' => $holderId, 'type' => 'fingerprint', 'identifier' => $pin, 'label' => 'جهاز البصمة']);

            return collect($kinds)->map(fn (string $kind) => DeviceCommand::create([
                'access_device_id' => $device->id, $column => $holderId, 'created_by' => $by?->id,
                'kind' => $kind, 'pin' => $pin, 'overwrite' => $overwrite, 'status' => DeviceCommand::QUEUED,
            ]));
        });
    }

    /**
     * «إعادة تعيين البصمة» for a member already on the device (owner's decision, 2026-12-07): the face, the finger or
     * both taken again over the old ones. No «add» is sent, so their user on the device and any suspend stay as they
     * are. The same rules as the first enrollment: a paid membership, and one round at a time.
     *
     * @param  'face'|'finger'|'both'  $part
     * @return Collection<int, DeviceCommand>
     */
    public function reenroll(AccessDevice $device, Member $member, string $part, ?User $by): Collection
    {
        self::takesCommands($device);
        if (! $member->hasPaidMembership()) {
            throw new BusinessRuleException('device.no_membership', Member::NO_MEMBERSHIP_TO_ENROLL);
        }
        $pin = self::devicePin($member);
        if ($pin === null) {
            throw new BusinessRuleException('device.not_on_device', 'المشترك غير مسجّل على جهاز البوابة بعد: فعّله أولًا.');
        }

        return $this->queueEnrollment($device, 'member', $member->id, fn () => $pin, $by, 'تسجيل هذا المشترك على الجهاز جارٍ الآن.', DeviceCommand::RESET_PARTS[$part], true);
    }

    /**
     * «إعادة تعيين البصمة» for a staff member on the device, as for a member (reenroll): only her face or finger, never
     * her user on the device.
     *
     * @param  'face'|'finger'|'both'  $part
     * @return Collection<int, DeviceCommand>
     */
    public function reenrollStaff(AccessDevice $device, Employee $employee, string $part, ?User $by): Collection
    {
        if (! self::staffOnDevice($employee)) {
            throw new BusinessRuleException('device.not_on_device', 'الموظف غير مسجّل على جهاز البوابة بعد: سجّله أولًا.');
        }

        return $this->queueEnrollment($device, 'employee', $employee->id, fn () => self::staffPinFor($employee), $by, 'تسجيل هذا الموظف على الجهاز جارٍ الآن.', DeviceCommand::RESET_PARTS[$part], true, $employee->user_id);
    }

    /**
     * The latest «إعادة تعيين البصمة» of a holder newer than $after, command by command: its last command, and the face
     * just before it on the same device when that was part of the same reset (both). Null when there is none.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function resetRound(string $column, int $holderId, int $after): ?array
    {
        $last = DeviceCommand::where($column, $holderId)->where('overwrite', true)->where('id', '>', $after)->latest('id')->first();
        if (! $last) {
            return null;
        }
        $ids = [$last->id];
        if ($last->kind === 'enroll_finger') {
            $before = DeviceCommand::where($column, $holderId)->where('access_device_id', $last->access_device_id)->where('id', '<', $last->id)->latest('id')->first();
            if ($before && $before->overwrite && $before->kind === 'enroll_face') {
                array_unshift($ids, $before->id);
            }
        }

        return DeviceCommand::with('device:id,name')->whereIn('id', $ids)->orderBy('id')->get()->map(fn (DeviceCommand $c) => self::row($c))->all();
    }

    /**
     * Queue one of the device's own commands (DeviceCommand::DEVICE): take the server's settings again, or restart.
     * One of each at a time.
     */
    public function forDevice(AccessDevice $device, string $kind, ?User $by): DeviceCommand
    {
        if (! in_array($kind, DeviceCommand::DEVICE, true)) {
            throw new \InvalidArgumentException('Not a device command.');
        }

        return DB::transaction(function () use ($device, $kind, $by) {
            AccessDevice::whereKey($device->id)->lockForUpdate()->first();
            if (DeviceCommand::where('access_device_id', $device->id)->where('kind', $kind)->whereIn('status', DeviceCommand::OPEN)->exists()) {
                throw new BusinessRuleException('device.command_open', 'هذا الأمر بانتظار الجهاز أو قيد التنفيذ.');
            }

            return DeviceCommand::create([
                'access_device_id' => $device->id, 'member_id' => null, 'kind' => $kind, 'pin' => '',
                'status' => DeviceCommand::QUEUED, 'created_by' => $by?->id,
            ]);
        });
    }

    /** The device shook hands: it has the server's settings now, so a refresh or restart sent to it is done. */
    public function handshook(AccessDevice $device, string $serial, ?string $ip): void
    {
        $done = DeviceCommand::where('access_device_id', $device->id)->whereIn('kind', DeviceCommand::DEVICE)
            ->whereIn('status', [DeviceCommand::SENT, DeviceCommand::EXPIRED])->get();
        foreach ($done as $command) {
            $command->forceFill(['status' => DeviceCommand::DONE, 'finished_at' => now()])->save();
            $this->devices->note('command_done', $device, $serial, $ip, ['command' => $command->id, 'kind' => $command->kind], quiet: false);
        }
    }

    /**
     * The device's own commands lately, newest first, for its card.
     *
     * @return list<array<string, mixed>>
     */
    public static function deviceCommands(AccessDevice $device): array
    {
        return DeviceCommand::where('access_device_id', $device->id)->whereIn('kind', DeviceCommand::DEVICE)
            ->latest('id')->limit(3)->get()
            ->map(fn (DeviceCommand $c) => [
                'id' => $c->id, 'kind' => $c->kind, 'label' => DeviceCommand::KINDS[$c->kind] ?? $c->kind,
                'status' => $c->status, 'status_label' => DeviceCommand::STATUS_LABELS[$c->status] ?? $c->status,
                'ago' => $c->created_at->diffForHumans(),
            ])->all();
    }

    /** The line to answer getrequest with — the next queued command — or null while one is out or none waits. */
    public function next(AccessDevice $device, string $serial, ?string $ip): ?string
    {
        $sent = DB::transaction(function () use ($device) {
            AccessDevice::whereKey($device->id)->lockForUpdate()->first();
            $this->expire($device);

            if (DeviceCommand::where('access_device_id', $device->id)->where('status', DeviceCommand::SENT)->exists()) {
                return null;
            }
            $command = DeviceCommand::with(['member:id,full_name', 'employee:id,name', 'user:id,name'])->where('access_device_id', $device->id)->where('status', DeviceCommand::QUEUED)->orderBy('id')->first();
            $command?->forceFill(['status' => DeviceCommand::SENT, 'sent_at' => now()])->save();

            return $command;
        });
        if (! $sent) {
            return null;
        }
        $this->devices->note('command_sent', $device, $serial, $ip, ['command' => $sent->id, 'kind' => $sent->kind, 'pin' => $sent->pin, 'overwrite' => (bool) $sent->overwrite], quiet: false);

        return ZkPushProtocol::command($sent->id, $sent->kind, $sent->pin, (string) ($sent->member?->full_name ?? $sent->employee?->name ?? $sent->user?->name), (bool) $sent->overwrite);
    }

    /**
     * What the device reported on its commands (devicecmd). Return 0 or more is done; a negative one failed. A late
     * report on a command whose time ran out still counts. Unknown ids — another device's, or none — are ignored.
     *
     * @param  array<int, int>  $results
     */
    public function report(AccessDevice $device, array $results, string $serial, ?string $ip): void
    {
        foreach ($results as $id => $code) {
            $command = DB::transaction(function () use ($device, $id, $code) {
                $command = DeviceCommand::where('access_device_id', $device->id)->whereKey($id)
                    ->whereIn('status', [DeviceCommand::SENT, DeviceCommand::EXPIRED])->lockForUpdate()->first();
                if (! $command) {
                    return null;
                }
                $command->forceFill(['status' => $code >= 0 ? DeviceCommand::DONE : DeviceCommand::FAILED, 'return_code' => $code, 'finished_at' => now()])->save();
                if ($command->status === DeviceCommand::FAILED && $command->kind === 'user') {
                    $this->cancelRest($command);
                }
                if ($command->status === DeviceCommand::DONE) {
                    $this->enrollWhenComplete($command);
                    $this->forgetWhenRemoved($command);
                }

                return $command;
            });
            if ($command) {
                $this->devices->note($command->status === DeviceCommand::DONE ? 'command_done' : 'command_failed', $device, $serial, $ip,
                    ['command' => $command->id, 'kind' => $command->kind, 'pin' => $command->pin, 'overwrite' => (bool) $command->overwrite, 'return' => $code], quiet: false);
            }
        }
    }

    /** Reception's view of a member's enrollment on the devices: the latest round, command by command. */
    public static function progress(Member $member): array
    {
        // Only what came after the latest «حذف من الجهاز».
        $after = self::removedAt('member_id', $member->id);
        $last = DeviceCommand::where('member_id', $member->id)->where('kind', 'user')->where('id', '>', $after)->latest('id')->first();
        // A «إعادة تعيين البصمة» newer than the enrollment is what the card follows.
        $reset = self::resetRound('member_id', $member->id, max((int) $last?->id, $after));
        if ($reset !== null) {
            return $reset;
        }
        if (! $last) {
            return [];
        }

        return DeviceCommand::with('device:id,name')->where('member_id', $member->id)->where('access_device_id', $last->access_device_id)
            ->whereIn('kind', DeviceCommand::ENROLLMENT)->where('overwrite', false)->where('id', '>=', $last->id)->orderBy('id')->limit(count(DeviceCommand::ENROLLMENT))->get()
            ->map(fn (DeviceCommand $c) => self::row($c))->all();
    }

    /**
     * «إيقاف مؤقت» (suspend) or «إعادة التفعيل» (resume) on every door device the member can use: the member stays on
     * it with their face and finger, and is refused or let in again. The latest press wins: what was still waiting
     * from an earlier one is cancelled. Only for a member already put on a device (a device number on their file).
     *
     * @return Collection<int, DeviceCommand>
     */
    public function setAccess(Member $member, bool $suspend, ?User $by): Collection
    {
        $pin = self::devicePin($member);
        if ($pin === null) {
            throw new BusinessRuleException('device.not_on_device', 'المشترك غير مسجّل على جهاز البوابة بعد.');
        }
        $devices = self::devicesFor($member);
        if ($devices->isEmpty()) {
            throw new BusinessRuleException('device.none', 'لا يوجد جهاز بوابة يستقبل أوامر من النظام.');
        }

        return DB::transaction(function () use ($member, $suspend, $by, $pin, $devices) {
            $locked = Member::whereKey($member->id)->lockForUpdate()->firstOrFail();
            self::refuseWhileRemoving('member_id', $member->id);
            DeviceCommand::where('member_id', $member->id)->whereIn('kind', DeviceCommand::ACCESS)->where('status', DeviceCommand::QUEUED)
                ->update(['status' => DeviceCommand::CANCELLED, 'finished_at' => now(), 'updated_at' => now()]);
            $locked->forceFill($suspend
                ? ['device_suspended_at' => now(), 'device_suspended_by' => $by?->id]
                : ['device_suspended_at' => null, 'device_suspended_by' => null])->save();

            return $devices->map(fn (AccessDevice $device) => DeviceCommand::create([
                'access_device_id' => $device->id, 'member_id' => $member->id, 'created_by' => $by?->id,
                'kind' => $suspend ? 'suspend' : 'resume', 'pin' => $pin, 'status' => DeviceCommand::QUEUED,
            ]))->values();
        });
    }

    /** The member's last suspend or resume, device by device. */
    public static function accessProgress(Member $member): array
    {
        $after = self::removedAt('member_id', $member->id);

        return DeviceCommand::with('device:id,name')->where('member_id', $member->id)->whereIn('kind', DeviceCommand::ACCESS)->where('id', '>', $after)
            ->whereIn('id', DeviceCommand::selectRaw('max(id)')->where('member_id', $member->id)->whereIn('kind', DeviceCommand::ACCESS)
                ->where('status', '!=', DeviceCommand::CANCELLED)->groupBy('access_device_id'))
            ->orderBy('id')->get()->map(fn (DeviceCommand $c) => self::row($c))->all();
    }

    /** The member's number on the device when they were put on one (a device number on their file), else null. */
    public static function devicePin(Member $member): ?string
    {
        $known = AccessCredential::where('holder_type', 'member')->where('holder_id', $member->id)->where('type', 'fingerprint')
            ->orderBy('id')->value('identifier');

        return $known !== null && preg_match(ZkPushProtocol::PIN, $known) ? $known : null;
    }

    /** The devices a staff member is put on: the club's active ZKTeco PUSH devices for staff, in her branch or every branch. */
    public static function staffDevicesFor(?int $branchId): Collection
    {
        return AccessDevice::where('driver', ZkPushDevices::DRIVER)->where('is_active', true)
            ->whereIn('purpose', ['staff', 'both'])
            ->when($branchId, fn ($q) => $q->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId)))
            ->orderBy('id')->get();
    }

    /**
     * A staff member's number on the device when she has one: a device number linked to her employee file, else one
     * linked to her account (before 2026-12-08, or by hand on the devices page). Null when none.
     */
    public static function staffDevicePin(Employee $employee): ?string
    {
        $known = AccessCredential::where('type', 'fingerprint')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('holder_type', 'employee')->where('holder_id', $employee->id))
                ->when($employee->user_id, fn ($q, $account) => $q->orWhere(fn ($q) => $q->where('holder_type', 'user')->where('holder_id', $account))))
            ->orderByRaw("holder_type = 'employee' desc")->orderBy('id')->value('identifier');

        return $known !== null && preg_match(ZkPushProtocol::PIN, $known) ? $known : null;
    }

    /** Her number on the device: the one already hers, or EMPLOYEE_PIN_BASE plus her employee file's id. */
    public static function staffPinFor(Employee $employee): string
    {
        return self::staffDevicePin($employee) ?? (string) (self::EMPLOYEE_PIN_BASE + $employee->id);
    }

    /** The last enrollment round of a staff member, command by command. */
    public static function staffProgress(Employee $employee): array
    {
        // Every round takes the face; a round for a number linked by hand has no «add» before it.
        // Only what came after the latest «حذف من الجهاز».
        $after = self::removedAt('employee_id', $employee->id);
        $face = DeviceCommand::where('employee_id', $employee->id)->where('kind', 'enroll_face')->where('overwrite', false)->where('id', '>', $after)->latest('id')->first();
        // A «إعادة تعيين البصمة» newer than the enrollment is what the card follows.
        $reset = self::resetRound('employee_id', $employee->id, max((int) $face?->id, $after));
        if ($reset !== null) {
            return $reset;
        }
        if (! $face) {
            return [];
        }
        $same = fn () => DeviceCommand::where('employee_id', $employee->id)->where('access_device_id', $face->access_device_id)->where('overwrite', false);
        $earlierFace = (int) $same()->where('kind', 'enroll_face')->where('id', '<', $face->id)->max('id');
        $start = $same()->where('kind', 'user')->where('id', '<', $face->id)->where('id', '>', max($earlierFace, $after))->max('id') ?? $face->id;
        $finger = $same()->where('kind', 'enroll_finger')->where('id', '>', $face->id)->min('id') ?? $face->id;

        return DeviceCommand::with('device:id,name')->where('employee_id', $employee->id)->where('access_device_id', $face->access_device_id)
            ->whereIn('kind', DeviceCommand::ENROLLMENT)->where('overwrite', false)->whereBetween('id', [$start, $finger])->orderBy('id')->get()
            ->map(fn (DeviceCommand $c) => self::row($c))->all();
    }

    /**
     * Whether she is on a door device with her face and finger: both taken on one device by the system (prints stay
     * there between rounds) since her latest «حذف من الجهاز», or a number the club linked by hand with no enrollment
     * from here.
     */
    public static function staffOnDevice(Employee $employee): bool
    {
        return isset(self::staffDeviceStates([$employee->id])[$employee->id]);
    }

    /**
     * For a list of employee files at once (the employees list): who is on a door device, as staffOnDevice decides, and
     * whether their latest «إيقاف مؤقت» / «إعادة التفعيل» was a suspend. The same few queries for any number of files.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array{on_device: bool, suspended: bool}> keyed by employee id, only the files on a device
     */
    public static function staffDeviceStates(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }
        $accounts = Employee::whereIn('id', $employeeIds)->whereNotNull('user_id')->pluck('id', 'user_id');
        $withPin = AccessCredential::where('type', 'fingerprint')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('holder_type', 'employee')->whereIn('holder_id', $employeeIds))
                ->orWhere(fn ($q) => $q->where('holder_type', 'user')->whereIn('holder_id', $accounts->keys())))
            ->get(['holder_type', 'holder_id', 'identifier'])->filter(fn ($c) => preg_match(ZkPushProtocol::PIN, (string) $c->identifier))
            ->map(fn ($c) => $c->holder_type === 'employee' ? (int) $c->holder_id : (int) $accounts[$c->holder_id])
            ->unique()->values()->all();
        if ($withPin === []) {
            return [];
        }
        // Only what came after each one's latest «حذف من الجهاز» that every device carried out.
        $removed = DeviceCommand::whereIn('employee_id', $withPin)->where('kind', DeviceCommand::REMOVE)->whereNotNull('forgotten_at')
            ->groupBy('employee_id')->selectRaw('employee_id, max(id) as last')->pluck('last', 'employee_id');
        $since = fn ($row) => (int) $row->id > (int) ($removed[$row->employee_id] ?? 0);
        $taken = DeviceCommand::whereIn('employee_id', $withPin)->where('status', DeviceCommand::DONE)->whereIn('kind', ['enroll_face', 'enroll_finger'])
            ->get(['id', 'employee_id', 'access_device_id', 'kind'])->filter($since)
            ->groupBy(fn ($row) => $row->employee_id.'-'.$row->access_device_id)->filter(fn ($round) => $round->pluck('kind')->unique()->count() === 2)
            ->map(fn ($round) => (int) $round->first()->employee_id)->values()->all();
        // A reset (overwrite) is not an enrollment from here: a number linked by hand stays on the device after one.
        $enrolledFromHere = DeviceCommand::whereIn('employee_id', $withPin)->whereIn('kind', DeviceCommand::ENROLLMENT)->where('overwrite', false)
            ->get(['id', 'employee_id'])->filter($since)->map(fn ($row) => (int) $row->employee_id)->unique()->values()->all();
        $lastAccess = DeviceCommand::whereIn('id', DeviceCommand::selectRaw('max(id)')->whereIn('employee_id', $withPin)
            ->whereIn('kind', DeviceCommand::ACCESS)->where('status', '!=', DeviceCommand::CANCELLED)->groupBy('employee_id'))
            ->get(['id', 'employee_id', 'kind'])->filter($since)->pluck('kind', 'employee_id');

        $states = [];
        foreach ($withPin as $id) {
            if (in_array($id, $taken, true) || ! in_array($id, $enrolledFromHere, true)) {
                $states[$id] = ['on_device' => true, 'suspended' => ($lastAccess[$id] ?? null) === 'suspend'];
            }
        }

        return $states;
    }

    /**
     * «إيقاف مؤقت» or «إعادة التفعيل» for a staff member on every door device she is on: the end of her service, or its
     * reversal. She stays on the device with her prints. Nothing for someone not on a device, or with no device for
     * staff; the latest call wins over what was still waiting.
     *
     * @return Collection<int, DeviceCommand>
     */
    public function setStaffAccess(Employee $employee, bool $suspend, ?User $by): Collection
    {
        // Her number: the one linked to her, else the one the system put her on the device with — not one deleted from
        // it since («حذف من الجهاز»): a resume would put her back on the device.
        $pin = self::staffDevicePin($employee) ?? DeviceCommand::where('employee_id', $employee->id)->whereIn('kind', DeviceCommand::ENROLLMENT)
            ->where('status', DeviceCommand::DONE)->where('id', '>', self::removedAt('employee_id', $employee->id))->latest('id')->value('pin');
        if (DeviceCommand::where('employee_id', $employee->id)->where('kind', DeviceCommand::REMOVE)->whereIn('status', DeviceCommand::OPEN)->exists()) {
            return collect();
        }
        $devices = $pin === null ? collect() : self::staffDevicesOf($employee);
        if ($devices->isEmpty()) {
            return collect();
        }

        return DB::transaction(function () use ($employee, $suspend, $by, $pin, $devices) {
            Employee::whereKey($employee->id)->lockForUpdate()->first();
            // Ended: an enrollment still waiting would put her back as let in (undoing the suspend) — it is not sent.
            $waiting = $suspend ? [...DeviceCommand::ACCESS, ...DeviceCommand::ENROLLMENT] : DeviceCommand::ACCESS;
            DeviceCommand::where('employee_id', $employee->id)->whereIn('kind', $waiting)->where('status', DeviceCommand::QUEUED)
                ->update(['status' => DeviceCommand::CANCELLED, 'finished_at' => now(), 'updated_at' => now()]);

            return $devices->map(fn (AccessDevice $device) => DeviceCommand::create([
                'access_device_id' => $device->id, 'employee_id' => $employee->id, 'created_by' => $by?->id,
                'kind' => $suspend ? 'suspend' : 'resume', 'pin' => $pin, 'status' => DeviceCommand::QUEUED,
            ]))->values();
        });
    }

    /**
     * The door devices she is on: those the system took her face or finger on, or whose records were hers (her file, or
     * her account's number), whatever their purpose or branch now. None known: the staff devices of her branch.
     */
    private static function staffDevicesOf(Employee $employee): Collection
    {
        $known = AccessDevice::where('driver', ZkPushDevices::DRIVER)->where('is_active', true)
            ->where(fn ($q) => $q
                ->whereIn('id', DeviceCommand::where('employee_id', $employee->id)->whereIn('kind', DeviceCommand::ENROLLMENT)->where('status', DeviceCommand::DONE)->select('access_device_id'))
                ->orWhereIn('id', DevicePunch::where('holder_type', 'employee')->where('holder_id', $employee->id)->select('access_device_id'))
                ->when($employee->user_id, fn ($q, $account) => $q->orWhereIn('id', DevicePunch::where('holder_type', 'user')->where('holder_id', $account)->select('access_device_id'))))
            ->orderBy('id')->get();

        return $known->isNotEmpty() ? $known : self::staffDevicesFor($employee->branch_id);
    }

    /** Her last «إيقاف مؤقت» / «إعادة التفعيل», device by device. */
    public static function staffAccessProgress(Employee $employee): array
    {
        $after = self::removedAt('employee_id', $employee->id);

        return DeviceCommand::with('device:id,name')->where('employee_id', $employee->id)->whereIn('kind', DeviceCommand::ACCESS)->where('id', '>', $after)
            ->whereIn('id', DeviceCommand::selectRaw('max(id)')->where('employee_id', $employee->id)->whereIn('kind', DeviceCommand::ACCESS)
                ->where('status', '!=', DeviceCommand::CANCELLED)->groupBy('access_device_id'))
            ->orderBy('id')->get()->map(fn (DeviceCommand $c) => self::row($c))->all();
    }

    /** Whether her latest «إيقاف مؤقت» / «إعادة التفعيل» was a suspend. */
    public static function staffSuspended(Employee $employee): bool
    {
        return DeviceCommand::where('employee_id', $employee->id)->whereIn('kind', DeviceCommand::ACCESS)->where('id', '>', self::removedAt('employee_id', $employee->id))
            ->where('status', '!=', DeviceCommand::CANCELLED)->latest('id')->value('kind') === 'suspend';
    }

    private static function row(DeviceCommand $c): array
    {
        return [
            'id' => $c->id, 'kind' => $c->kind, 'label' => ($c->overwrite ? DeviceCommand::RESET_KINDS[$c->kind] ?? null : null)
                ?? (($c->employee_id || $c->user_id) ? DeviceCommand::STAFF_KINDS[$c->kind] ?? null : null) ?? DeviceCommand::KINDS[$c->kind] ?? $c->kind,
            'status' => $c->status, 'status_label' => DeviceCommand::STATUS_LABELS[$c->status] ?? $c->status,
            'return_code' => $c->return_code, 'pin' => $c->pin, 'device' => $c->device?->name,
            'reset' => (bool) $c->overwrite,
        ];
    }

    /** A sent command not answered in its time is given up, and what was to follow an unanswered «add» with it. */
    private function expire(AccessDevice $device): void
    {
        DeviceCommand::where('access_device_id', $device->id)->where('status', DeviceCommand::SENT)->get()
            ->filter(fn (DeviceCommand $c) => $c->sent_at->lt(now()->subSeconds(DeviceCommand::WAIT_SECONDS[$c->kind] ?? 60)))
            ->each(function (DeviceCommand $c) {
                $c->forceFill(['status' => DeviceCommand::EXPIRED, 'finished_at' => now()])->save();
                if ($c->kind === 'user') {
                    $this->cancelRest($c);
                }
            });
    }

    /** The member is not on the device: taking a face or a finger for them is not sent. */
    private function cancelRest(DeviceCommand $command): void
    {
        // An «add» whose person was deleted since (their id set null) has no round behind it: nothing of anyone else's.
        if (! $command->employee_id && ! $command->user_id && ! $command->member_id) {
            return;
        }
        $column = $command->employee_id ? 'employee_id' : ($command->user_id ? 'user_id' : 'member_id');
        DeviceCommand::where('access_device_id', $command->access_device_id)->where($column, $command->{$column})
            ->where('id', '>', $command->id)->where('status', DeviceCommand::QUEUED)
            ->update(['status' => DeviceCommand::CANCELLED, 'finished_at' => now(), 'updated_at' => now()]);
    }

    /**
     * «حذف من الجهاز» for a member (owner's decision, 2026-12-08): deleted, with their face and finger, from every door
     * device they are on. Only the number the system gave them (PIN_BASE plus their member number); one linked by hand
     * may be a user made on the device itself, and is refused. What was still waiting for them is not sent.
     *
     * @return Collection<int, DeviceCommand>
     */
    public function remove(Member $member, ?User $by): Collection
    {
        $pin = self::devicePin($member);
        if ($pin === null) {
            throw new BusinessRuleException('device.not_on_device', 'المشترك غير مسجّل على جهاز البوابة.');
        }
        $number = (int) preg_replace('/\D/', '', (string) $member->member_no);
        self::refuseLinkedByHand($pin, $number > 0 ? [(string) (self::PIN_BASE + $number)] : []);

        $known = AccessDevice::where('driver', ZkPushDevices::DRIVER)->where('is_active', true)
            ->where(fn ($q) => $q
                ->whereIn('id', DeviceCommand::where('member_id', $member->id)->whereIn('kind', DeviceCommand::ENROLLMENT)->where('status', DeviceCommand::DONE)->select('access_device_id'))
                ->orWhereIn('id', DevicePunch::where('holder_type', 'member')->where('holder_id', $member->id)->select('access_device_id')))
            ->orderBy('id')->get();

        return $this->queueRemoval('member_id', $member->id, $pin, $known->isNotEmpty() ? $known : self::devicesFor($member), $by,
            fn () => Member::whereKey($member->id)->lockForUpdate()->first());
    }

    /**
     * «حذف من الجهاز» for a staff member, with or without an account, whether or not her service has ended: as for a
     * member, from every door device she is on, and only a number the system gave her (by file, or by account before
     * 2026-12-08).
     *
     * @return Collection<int, DeviceCommand>
     */
    public function removeStaff(Employee $employee, ?User $by): Collection
    {
        $pin = self::staffDevicePin($employee);
        if ($pin === null) {
            throw new BusinessRuleException('device.not_on_device', 'الموظف غير مسجّل على جهاز البوابة.');
        }
        self::refuseLinkedByHand($pin, self::systemPins($employee));

        return $this->queueRemoval('employee_id', $employee->id, $pin, self::staffDevicesOf($employee), $by,
            fn () => Employee::whereKey($employee->id)->lockForUpdate()->first(), $employee->user_id);
    }

    /** @param  list<string>  $given  the numbers the system gives this person */
    private static function refuseLinkedByHand(string $pin, array $given): void
    {
        if (! in_array($pin, $given, true) || (int) $pin < ZkPushProtocol::REMOVABLE_FROM) {
            throw new BusinessRuleException('device.linked_by_hand', 'رقم الجهاز '.$pin.' رُبط يدويًا من صفحة الأجهزة: احذفه من الجهاز نفسه.');
        }
    }

    private static function refuseWhileRemoving(string $column, int $holderId): void
    {
        if (DeviceCommand::where($column, $holderId)->where('kind', DeviceCommand::REMOVE)->whereIn('status', DeviceCommand::OPEN)->exists()) {
            throw new BusinessRuleException('device.removal_running', 'الحذف من الجهاز جارٍ الآن: انتظر نتيجته.');
        }
    }

    /**
     * @param  callable(): mixed  $lock  locks the person's row, so two presses queue one removal
     * @return Collection<int, DeviceCommand>
     */
    private function queueRemoval(string $column, int $holderId, string $pin, Collection $devices, ?User $by, callable $lock, ?int $accountId = null): Collection
    {
        if ($devices->isEmpty()) {
            throw new BusinessRuleException('device.none', 'لا يوجد جهاز بوابة يستقبل أوامر من النظام.');
        }

        return DB::transaction(function () use ($column, $holderId, $pin, $devices, $by, $lock, $accountId) {
            $lock();
            self::refuseWhileRemoving($column, $holderId);
            // An enrollment, reset, suspend or resume still waiting would put them back, or act on someone gone.
            DeviceCommand::where($column, $holderId)->whereIn('kind', [...DeviceCommand::ENROLLMENT, ...DeviceCommand::ACCESS])->where('status', DeviceCommand::QUEUED)
                ->update(['status' => DeviceCommand::CANCELLED, 'finished_at' => now(), 'updated_at' => now()]);

            // Pressed again after a device failed: only where they are still on it. A device that already deleted
            // them (nothing enrolled there since) is not asked again.
            $gone = self::latestRemovals($column, $holderId)->where('status', DeviceCommand::DONE)->pluck('access_device_id')->all();
            $devices = $devices->reject(fn (AccessDevice $device) => in_array($device->id, $gone, true));
            if ($devices->isEmpty()) {
                $this->forget($column, $holderId, $pin);

                return collect();
            }

            return $devices->map(fn (AccessDevice $device) => DeviceCommand::create([
                'access_device_id' => $device->id, $column => $holderId, 'user_id' => $accountId, 'created_by' => $by?->id,
                'kind' => DeviceCommand::REMOVE, 'pin' => $pin, 'status' => DeviceCommand::QUEUED,
            ]))->values();
        });
    }

    /** The latest «حذف من الجهاز» on each device since the person was last enrolled, command by command. */
    public static function removalProgress(string $column, int $holderId): array
    {
        return self::latestRemovals($column, $holderId)->map(fn (DeviceCommand $c) => self::row($c))->all();
    }

    /** @return Collection<int, DeviceCommand> */
    private static function latestRemovals(string $column, int $holderId): Collection
    {
        $since = (int) DeviceCommand::where($column, $holderId)->whereIn('kind', DeviceCommand::ENROLLMENT)->where('status', '!=', DeviceCommand::CANCELLED)->max('id');

        return DeviceCommand::with('device:id,name')->where($column, $holderId)->where('kind', DeviceCommand::REMOVE)->where('id', '>', $since)
            ->whereIn('id', DeviceCommand::selectRaw('max(id)')->where($column, $holderId)->where('kind', DeviceCommand::REMOVE)->groupBy('access_device_id'))
            ->orderBy('id')->get();
    }

    /**
     * The id of the person's latest removal that every device carried out (the system then forgot their number): what
     * the card shows starts after it. A removal only partly done changes nothing: they are still on a device.
     */
    private static function removedAt(string $column, int $holderId): int
    {
        return (int) DeviceCommand::where($column, $holderId)->where('kind', DeviceCommand::REMOVE)->whereNotNull('forgotten_at')->max('id');
    }

    /**
     * «إلغاء الحذف»: what of a removal still waits for a device (one that has not connected) is not sent. The person
     * stays on the device as they were: a member suspended, or a staff member whose service ended, is stopped again.
     */
    public function cancelRemoval(Member|Employee $person, ?User $by): void
    {
        $column = $person instanceof Member ? 'member_id' : 'employee_id';
        $cancelled = DB::transaction(function () use ($person, $column) {
            $person::whereKey($person->id)->lockForUpdate()->first();

            return DeviceCommand::where($column, $person->id)->where('kind', DeviceCommand::REMOVE)->where('status', DeviceCommand::QUEUED)
                ->update(['status' => DeviceCommand::CANCELLED, 'finished_at' => now(), 'updated_at' => now()]);
        });
        if ($cancelled === 0) {
            throw new BusinessRuleException('device.no_removal', 'لا يوجد حذف بالانتظار: ما أُرسل للجهاز ينتظر ردّه.');
        }
        if (DeviceCommand::where($column, $person->id)->where('kind', DeviceCommand::REMOVE)->whereIn('status', DeviceCommand::OPEN)->exists()) {
            return;
        }
        $person->refresh();
        if ($person instanceof Member && $person->isDeviceSuspended() && self::devicePin($person) !== null) {
            $this->setAccess($person, true, $by);
        } elseif ($person instanceof Employee && $person->status === 'terminated') {
            $this->setStaffAccess($person, true, $by);
        }
    }

    /**
     * Every device said done to its latest «حذف من الجهاز»: the system forgets the number it gave the person (their
     * past entries and attendance keep it), and a member's suspend with it, so they can be enrolled again. While a
     * device has not, they stay on it.
     */
    private function forgetWhenRemoved(DeviceCommand $command): void
    {
        if ($command->kind !== DeviceCommand::REMOVE || (! $command->member_id && ! $command->employee_id)) {
            return;
        }
        $column = $command->member_id ? 'member_id' : 'employee_id';
        $holderId = (int) $command->{$column};
        ($column === 'member_id' ? Member::query() : Employee::query())->whereKey($holderId)->lockForUpdate()->first();
        // This removal must be the person's latest on its device, with nothing enrolled since (an enrollment pressed at
        // the same moment puts them back), and every device of the round must have said done.
        $round = self::latestRemovals($column, $holderId);
        if (! $round->contains('id', $command->id) || $round->contains(fn (DeviceCommand $c) => $c->status !== DeviceCommand::DONE)) {
            return;
        }
        $this->forget($column, $holderId, $command->pin);
    }

    /** The system forgets the number it gave the person, and marks the round of removals that did it. */
    private function forget(string $column, int $holderId, string $pin): void
    {
        DeviceCommand::whereIn('id', self::latestRemovals($column, $holderId)->where('status', DeviceCommand::DONE)->pluck('id'))
            ->whereNull('forgotten_at')->update(['forgotten_at' => now(), 'updated_at' => now()]);

        if ($column === 'member_id') {
            AccessCredential::where('type', 'fingerprint')->where('holder_type', 'member')->where('holder_id', $holderId)
                ->where('identifier', $pin)->delete();
            Member::whereKey($holderId)->first()?->forceFill(['device_suspended_at' => null, 'device_suspended_by' => null])->save();

            return;
        }
        $account = Employee::whereKey($holderId)->value('user_id');
        AccessCredential::where('type', 'fingerprint')->where('identifier', $pin)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('holder_type', 'employee')->where('holder_id', $holderId))
                ->when($account, fn ($q, $account) => $q->orWhere(fn ($q) => $q->where('holder_type', 'user')->where('holder_id', $account))))
            ->delete();
    }

    /** Face and finger both taken on the device in this round: the member is enrolled, by whom pressed the button. */
    private function enrollWhenComplete(DeviceCommand $command): void
    {
        if (! $command->member_id || $command->kind === 'user') {
            return;
        }
        $round = DeviceCommand::where('member_id', $command->member_id)->where('access_device_id', $command->access_device_id)
            ->where('kind', 'user')->where('id', '<', $command->id)->max('id');
        $done = DeviceCommand::where('member_id', $command->member_id)->where('access_device_id', $command->access_device_id)
            ->where('id', '>', (int) $round)->where('status', DeviceCommand::DONE)->whereIn('kind', ['enroll_face', 'enroll_finger'])
            ->distinct()->count('kind');
        if ($done < 2) {
            return;
        }
        $member = Member::whereKey($command->member_id)->lockForUpdate()->first();
        if ($member && ! $member->isEnrolled()) {
            $member->forceFill(['enrolled_at' => now(), 'enrolled_by' => $command->created_by])->save();
            // Her first day: what she bought waiting for it starts today (2026-12-10).
            app(MembershipService::class)->startWaitingFor($member, CarbonImmutable::now(app(TenantContext::class)->get()?->timezone ?: config('app.timezone'))->startOfDay());
        }
    }
}
