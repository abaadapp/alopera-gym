<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change to a membership staff asked management to approve (2026-12-10): a move to a higher plan (approved, then
 * collected at the desk exactly as approved) or a new start date (done on approval).
 */
class MembershipRequest extends Model
{
    use BelongsToTenant;

    public const UPGRADE = 'upgrade';

    public const START_DATE = 'start_date';

    public const TYPES = [self::UPGRADE => 'انتقال لباقة أعلى', self::START_DATE => 'تعديل تاريخ البداية'];

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DONE = 'done';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    public const STATUSES = [
        self::PENDING => 'بانتظار الاعتماد', self::APPROVED => 'معتمد — بانتظار التحصيل', self::DONE => 'نُفّذ',
        self::REJECTED => 'مرفوض', self::WITHDRAWN => 'مسحوب',
    ];

    protected $table = 'gym_membership_requests';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'difference' => 'decimal:3', 'decided_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::PENDING, self::APPROVED], true);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'result_membership_id');
    }

    public function plan(): ?MembershipPlan
    {
        return isset($this->data['membership_plan_id']) ? MembershipPlan::withTrashed()->find($this->data['membership_plan_id']) : null;
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
