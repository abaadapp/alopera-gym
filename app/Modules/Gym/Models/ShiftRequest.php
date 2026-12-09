<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request from a member of staff (2026-12-09): a swap with a colleague (each takes the other's day), a colleague
 * covering her day, an emergency change of one day, or a punch correction. Swaps and covers wait for the colleague,
 * then all wait for management.
 */
class ShiftRequest extends Model
{
    use BelongsToTenant;

    public const SWAP = 'swap';

    public const COVER = 'cover';

    public const EMERGENCY = 'emergency';

    public const CORRECTION = 'correction';

    public const TYPES = [self::SWAP => 'تبديل مع زميلة', self::COVER => 'زميلة تغطي دوامي', self::EMERGENCY => 'تغيير طارئ', self::CORRECTION => 'تصحيح بصمة'];

    public const AWAITING_COLLEAGUE = 'awaiting_colleague';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    public const STATUSES = [
        self::AWAITING_COLLEAGUE => 'بانتظار الزميلة', self::PENDING => 'بانتظار الإدارة', self::APPROVED => 'معتمد',
        self::REJECTED => 'مرفوض', self::DECLINED => 'رفضته الزميلة', self::WITHDRAWN => 'مسحوب',
    ];

    protected $table = 'gym_shift_requests';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['change' => 'array', 'colleague_answered_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::AWAITING_COLLEAGUE, self::PENDING], true);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function colleague(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'colleague_id');
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(ShiftDay::class, 'shift_day_id');
    }

    public function colleagueDay(): BelongsTo
    {
        return $this->belongsTo(ShiftDay::class, 'colleague_day_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
