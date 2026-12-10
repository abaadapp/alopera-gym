<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry record a ZKTeco PUSH terminal sent (ATTLOG): the person's number on the device, when, how it was read,
 * and what the system made of it. Kept once per device, number and time.
 */
class DevicePunch extends Model
{
    use BelongsToTenant;

    /** What became of a record, in the owner's words. */
    public const OUTCOMES = [
        'member' => 'دخول مشترك',
        'staff' => 'حضور أو انصراف موظف',
        'staff_door' => 'دخول أو خروج موظف — ليس حضورًا (الحضور بالإصبع)',
        'unlinked' => 'رقم غير مربوط بأحد',
        'not_for_staff' => 'موظف على جهاز غير مخصص للموظفين',
        'before_listing' => 'قبل إضافة الجهاز للنظام',
        'bad_time' => 'وقت غير صحيح في الجهاز',
    ];

    /**
     * The verify codes that are a staff member's attendance (owner's decision, 2026-12-10): her finger only. Her face, a
     * card or a code lets her through the door and is kept as staff_door, never opening or closing her day.
     */
    public const ATTENDANCE_VERIFY = [1];

    /** How the device read the person (the record's verify code). */
    public const METHODS = [0 => 'pin', 1 => 'fingerprint', 2 => 'card', 3 => 'pin', 4 => 'card', 15 => 'face', 25 => 'palm'];

    protected $table = 'gym_device_punches';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['punched_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AccessDevice::class, 'access_device_id');
    }

    public function checkIn(): BelongsTo
    {
        return $this->belongsTo(CheckIn::class);
    }

    public function staffAttendance(): BelongsTo
    {
        return $this->belongsTo(StaffAttendance::class);
    }

    public static function method(?int $verify): string
    {
        return self::METHODS[$verify] ?? 'device';
    }
}
