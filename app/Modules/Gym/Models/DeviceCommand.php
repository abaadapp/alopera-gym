<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A command for a ZKTeco PUSH device: put a member on it, open its screen to take the member's face or finger, let
 * them in or not — or, for the device itself, have it take the server's settings again (refresh, reboot).
 * The device takes one with getrequest and answers it with devicecmd (ZkPushCommands). The only delete is «حذف من
 * الجهاز» (remove, 2026-12-08): one user by a number the system gave. The wire text is built from the kind
 * (ZkPushProtocol::command), never stored.
 */
class DeviceCommand extends Model
{
    use BelongsToTenant;

    /** The kinds, in the order an enrollment sends them, with the owner's words. */
    public const KINDS = [
        'user' => 'إضافة المشترك إلى الجهاز',
        'enroll_face' => 'تسجيل بصمة الوجه',
        'enroll_finger' => 'تسجيل بصمة الإصبع',
        'suspend' => 'إيقاف مؤقت على الجهاز',
        'resume' => 'إعادة التفعيل على الجهاز',
        'refresh' => 'تحديث إعدادات الجهاز من النظام',
        'reboot' => 'إعادة تشغيل الجهاز',
        'remove' => 'حذف المشترك من الجهاز',
    ];

    /** The words that differ for a staff member's commands (user_id instead of member_id). */
    public const STAFF_KINDS = ['user' => 'إضافة الموظف إلى الجهاز', 'remove' => 'حذف الموظف من الجهاز'];

    /** The words for a face or finger taken again over the old one (overwrite, «إعادة تعيين البصمة»). */
    public const RESET_KINDS = ['enroll_face' => 'إعادة تسجيل الوجه', 'enroll_finger' => 'إعادة تسجيل بصمة الإصبع'];

    /** What «إعادة تعيين البصمة» takes again: the face, the finger, or both, in the order they are sent. */
    public const RESET_PARTS = ['face' => ['enroll_face'], 'finger' => ['enroll_finger'], 'both' => ['enroll_face', 'enroll_finger']];

    /** The commands of an enrollment, in order. */
    public const ENROLLMENT = ['user', 'enroll_face', 'enroll_finger'];

    /** The commands that let a member in or not, without touching their prints. */
    public const ACCESS = ['suspend', 'resume'];

    /**
     * The device's own commands, pressed by the owner: no member, no number on the device. Each ends when the device
     * shakes hands again (it has then taken the server's settings), or by its report.
     */
    public const DEVICE = ['refresh', 'reboot'];

    /** «حذف من الجهاز»: the person, with their face and finger, deleted from the device (2026-12-08). */
    public const REMOVE = 'remove';

    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    public const OPEN = [self::QUEUED, self::SENT];

    /**
     * How long a sent command is waited for: putting a user on the device is at once; an enrollment waits for the
     * person in front of the screen (the device itself gives up after its retries).
     */
    public const WAIT_SECONDS = ['user' => 60, 'enroll_face' => 180, 'enroll_finger' => 180, 'suspend' => 60, 'resume' => 60, 'refresh' => 90, 'reboot' => 240, 'remove' => 60];

    public const STATUS_LABELS = [
        self::QUEUED => 'بالانتظار',
        self::SENT => 'على الجهاز الآن',
        self::DONE => 'تم',
        self::FAILED => 'لم يتم',
        self::EXPIRED => 'انتهى الوقت',
        self::CANCELLED => 'أُلغي',
    ];

    protected $table = 'gym_device_commands';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * A row written with only the account (older code, imports, the demo) is given the account's employee file, so
     * whatever reads by file (2026-12-08) still sees it.
     */
    protected static function booted(): void
    {
        static::creating(function (self $row) {
            if ($row->employee_id === null && $row->user_id !== null) {
                $row->employee_id = Employee::where('user_id', $row->user_id)->value('id');
            }
        });
    }

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'finished_at' => 'datetime', 'forgotten_at' => 'datetime', 'return_code' => 'integer', 'overwrite' => 'boolean'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AccessDevice::class, 'access_device_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** A staff member's sign-in account, for her own commands (2026-12-05). */
    /** The staff member's employee file (2026-12-08): her commands are by file, with or without an account. */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
