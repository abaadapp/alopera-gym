<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Finance\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A membership bought online, waiting for its payment (MembershipCheckouts). Not a sale: its invoice is an unnumbered
 * draft (hidden everywhere by Invoice's «issued» scope) until Paymob confirms the money.
 */
class MembershipCheckout extends Model
{
    use BelongsToTenant;

    public const OPEN = 'open';

    public const COMPLETED = 'completed';

    public const ABANDONED = 'abandoned';

    protected $table = 'gym_membership_checkouts';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime', 'options' => 'array', 'health_required' => 'boolean', 'health_confirmed_at' => 'datetime'];
    }

    /**
     * Does her page ask her health answers before paying? While it may still be paid: when she has none on her file, or
     * when the link was sent for a new member from «اشتراك جديد» (reception answered for her; she confirms them
     * herself) — until she has answered on it.
     */
    public function needsHealth(?Member $member): bool
    {
        if ($this->status !== self::OPEN || $this->health_confirmed_at !== null) {
            return false;
        }

        return $this->health_required || ! is_array($member?->health_answers) || $member->health_answers === [];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id')->withTrashed();
    }

    /** The draft while open (outside the «issued» scope), the sale's invoice once completed. */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScope('issued');
    }
}
