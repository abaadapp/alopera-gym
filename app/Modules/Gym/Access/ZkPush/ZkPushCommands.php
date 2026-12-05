<?php

namespace App\Modules\Gym\Access\ZkPush;

use App\Core\Support\BusinessRuleException;
use App\Models\User;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\Member;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The commands a ZKTeco PUSH device is sent (phase 2, docs/DEVICES.md): reception presses «تسجيل على الجهاز» for a new
 * member, and the device is told to add the member, then to open its screen for the face, then for a finger. One is
 * out at a time; each waits for the device's report (devicecmd) or its time (DeviceCommand::WAIT_SECONDS). When the
 * face and the finger are both reported taken, the member is enrolled (تفعيل المشترك) by the one who pressed.
 *
 * Runs in the device's club (the controller's tenant context). Nothing here deletes anything on the device.
 */
final class ZkPushCommands
{
    /** A member's number on the device sits above this, clear of the users the device held before the system. */
    public const PIN_BASE = 100000;

    /** A staff member's (owner's or user's) number on the device: this plus their account's id, apart from members'. */
    public const STAFF_PIN_BASE = 900000;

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
     * Queue the member's enrollment on the device: add them, take the face, take a finger. Refused while one is
     * still open for them, or when their device number belongs to someone else.
     *
     * @return Collection<int, DeviceCommand>
     */
    public function enroll(AccessDevice $device, Member $member, ?User $by): Collection
    {
        if ($device->driver !== ZkPushDevices::DRIVER || ! $device->is_active) {
            throw new BusinessRuleException('device.no_commands', 'هذا الجهاز لا يستقبل أوامر من النظام.');
        }

        return DB::transaction(function () use ($device, $member, $by) {
            AccessDevice::whereKey($device->id)->lockForUpdate()->first();
            if (DeviceCommand::where('access_device_id', $device->id)->where('member_id', $member->id)->whereIn('kind', DeviceCommand::ENROLLMENT)->whereIn('status', DeviceCommand::OPEN)->exists()) {
                throw new BusinessRuleException('device.enrollment_running', 'تسجيل هذا المشترك على الجهاز جارٍ الآن.');
            }

            $pin = self::pinFor($member);
            $holder = AccessCredential::where('type', 'fingerprint')->where('identifier', $pin)->first();
            if ($holder && ! ($holder->holder_type === 'member' && (int) $holder->holder_id === $member->id)) {
                throw new BusinessRuleException('device.pin_taken', 'رقم الجهاز '.$pin.' مسجّل لشخص آخر في النظام.');
            }
            $holder ??= AccessCredential::create(['holder_type' => 'member', 'holder_id' => $member->id, 'type' => 'fingerprint', 'identifier' => $pin, 'label' => 'جهاز البصمة']);

            return collect(DeviceCommand::ENROLLMENT)->map(fn (string $kind) => DeviceCommand::create([
                'access_device_id' => $device->id, 'member_id' => $member->id, 'created_by' => $by?->id,
                'kind' => $kind, 'pin' => $pin, 'status' => DeviceCommand::QUEUED,
            ]));
        });
    }

    /** The devices staff can be enrolled on: the club's active ZKTeco PUSH devices that admit staff. */
    public static function staffDevices(User $staff): Collection
    {
        return AccessDevice::where('driver', ZkPushDevices::DRIVER)->where('is_active', true)
            ->whereIn('purpose', ['staff', 'both'])
            ->when($staff->branch_id, fn ($q) => $q->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $staff->branch_id)))
            ->orderBy('id')->get();
    }

    /** The staff member's number on the device: the fingerprint number already on their account, or STAFF_PIN_BASE + id. */
    public static function staffPin(User $staff): string
    {
        return self::staffDevicePin($staff) ?? (string) (self::STAFF_PIN_BASE + $staff->id);
    }

    /** The staff member's number when they were put on a device (a fingerprint number on their account), else null. */
    public static function staffDevicePin(User $staff): ?string
    {
        $known = AccessCredential::where('holder_type', 'user')->where('holder_id', $staff->id)->where('type', 'fingerprint')
            ->orderBy('id')->value('identifier');

        return $known !== null && preg_match(ZkPushProtocol::PIN, $known) ? $known : null;
    }

    /**
     * Queue a staff member's enrollment (an owner or a user, by their sign-in account): add them, take the face, take a
     * finger — as for a member. Their device number is kept on their account, so their reads become their attendance.
     *
     * @return Collection<int, DeviceCommand>
     */
    public function enrollStaff(AccessDevice $device, User $staff, ?User $by): Collection
    {
        if ($device->driver !== ZkPushDevices::DRIVER || ! $device->is_active) {
            throw new BusinessRuleException('device.no_commands', 'هذا الجهاز لا يستقبل أوامر من النظام.');
        }
        if (! $staff->is_active) {
            throw new BusinessRuleException('device.staff_inactive', 'حساب هذا الموظف موقوف.');
        }

        return DB::transaction(function () use ($device, $staff, $by) {
            AccessDevice::whereKey($device->id)->lockForUpdate()->first();
            if (DeviceCommand::where('access_device_id', $device->id)->where('user_id', $staff->id)->whereIn('kind', DeviceCommand::ENROLLMENT)->whereIn('status', DeviceCommand::OPEN)->exists()) {
                throw new BusinessRuleException('device.enrollment_running', 'تسجيل هذا الموظف على الجهاز جارٍ الآن.');
            }

            $pin = self::staffPin($staff);
            $holder = AccessCredential::where('type', 'fingerprint')->where('identifier', $pin)->first();
            if ($holder && ! ($holder->holder_type === 'user' && (int) $holder->holder_id === $staff->id)) {
                throw new BusinessRuleException('device.pin_taken', 'رقم الجهاز '.$pin.' مسجّل لشخص آخر في النظام.');
            }
            $holder ??= AccessCredential::create(['holder_type' => 'user', 'holder_id' => $staff->id, 'type' => 'fingerprint', 'identifier' => $pin, 'label' => 'جهاز البصمة']);

            return collect(DeviceCommand::ENROLLMENT)->map(fn (string $kind) => DeviceCommand::create([
                'access_device_id' => $device->id, 'user_id' => $staff->id, 'created_by' => $by?->id,
                'kind' => $kind, 'pin' => $pin, 'status' => DeviceCommand::QUEUED,
            ]));
        });
    }

    /** The staff member's enrollment on the devices: the latest round, command by command. */
    public static function staffProgress(User $staff): array
    {
        $last = DeviceCommand::where('user_id', $staff->id)->where('kind', 'user')->latest('id')->first();
        if (! $last) {
            return [];
        }

        return DeviceCommand::with('device:id,name')->where('user_id', $staff->id)->where('access_device_id', $last->access_device_id)
            ->whereIn('kind', DeviceCommand::ENROLLMENT)->where('id', '>=', $last->id)->orderBy('id')->limit(count(DeviceCommand::ENROLLMENT))->get()
            ->map(fn (DeviceCommand $c) => self::row($c))->all();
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
            $command = DeviceCommand::with(['member:id,full_name', 'user.employee:id,user_id,name'])->where('access_device_id', $device->id)->where('status', DeviceCommand::QUEUED)->orderBy('id')->first();
            $command?->forceFill(['status' => DeviceCommand::SENT, 'sent_at' => now()])->save();

            return $command;
        });
        if (! $sent) {
            return null;
        }
        $this->devices->note('command_sent', $device, $serial, $ip, ['command' => $sent->id, 'kind' => $sent->kind, 'pin' => $sent->pin], quiet: false);

        return ZkPushProtocol::command($sent->id, $sent->kind, $sent->pin, (string) ($sent->member?->full_name ?? $sent->user?->staffName()));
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
                }

                return $command;
            });
            if ($command) {
                $this->devices->note($command->status === DeviceCommand::DONE ? 'command_done' : 'command_failed', $device, $serial, $ip,
                    ['command' => $command->id, 'kind' => $command->kind, 'pin' => $command->pin, 'return' => $code], quiet: false);
            }
        }
    }

    /** Reception's view of a member's enrollment on the devices: the latest round, command by command. */
    public static function progress(Member $member): array
    {
        $last = DeviceCommand::where('member_id', $member->id)->where('kind', 'user')->latest('id')->first();
        if (! $last) {
            return [];
        }

        return DeviceCommand::with('device:id,name')->where('member_id', $member->id)->where('access_device_id', $last->access_device_id)
            ->whereIn('kind', DeviceCommand::ENROLLMENT)->where('id', '>=', $last->id)->orderBy('id')->limit(count(DeviceCommand::ENROLLMENT))->get()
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
        return DeviceCommand::with('device:id,name')->where('member_id', $member->id)->whereIn('kind', DeviceCommand::ACCESS)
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

    private static function row(DeviceCommand $c): array
    {
        return [
            'id' => $c->id, 'kind' => $c->kind, 'label' => DeviceCommand::KINDS[$c->kind] ?? $c->kind,
            'status' => $c->status, 'status_label' => DeviceCommand::STATUS_LABELS[$c->status] ?? $c->status,
            'return_code' => $c->return_code, 'pin' => $c->pin, 'device' => $c->device?->name,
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

    /** The person is not on the device: taking a face or a finger for them is not sent (theirs only: member or user). */
    private function cancelRest(DeviceCommand $command): void
    {
        if (! $command->member_id && ! $command->user_id) {
            return;
        }
        DeviceCommand::where('access_device_id', $command->access_device_id)
            ->when($command->member_id, fn ($q) => $q->where('member_id', $command->member_id), fn ($q) => $q->where('user_id', $command->user_id))
            ->whereIn('kind', DeviceCommand::ENROLLMENT)
            ->where('id', '>', $command->id)->where('status', DeviceCommand::QUEUED)
            ->update(['status' => DeviceCommand::CANCELLED, 'finished_at' => now(), 'updated_at' => now()]);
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
        }
    }
}
