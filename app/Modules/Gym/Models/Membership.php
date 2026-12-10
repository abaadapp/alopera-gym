<?php

namespace App\Modules\Gym\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use App\Models\Branch;
use App\Modules\Finance\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One period of membership. Lifecycle:
 *
 *   pending ──paid──▶ scheduled ──start date──▶ active ──end date──▶ expired
 *      │                  │                      │  ▲
 *      └──────cancel──────┴───────cancel─────────┤  │ resume (end date extended)
 *                                                ▼  │
 *                                               frozen
 *
 * Only a confirmed payment moves a membership out of `pending`.
 */
class Membership extends Model
{
    use Auditable, BelongsToTenant;

    public const PENDING = 'pending';

    public const SCHEDULED = 'scheduled';

    public const ACTIVE = 'active';

    public const FROZEN = 'frozen';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    public const KIND_NEW = 'new';

    public const KIND_RENEWAL = 'renewal';

    public const KIND_UPGRADE = 'upgrade';

    /** Arabic labels for exports (the UI has its own copy in resources/js/lib/labels.ts). */
    public const STATUS_LABELS = [
        self::PENDING => 'بانتظار الدفع', self::SCHEDULED => 'مجدولة', self::ACTIVE => 'نشطة',
        self::FROZEN => 'مجمّدة', self::EXPIRED => 'منتهية', self::CANCELLED => 'ملغاة',
    ];

    public const KIND_LABELS = [self::KIND_NEW => 'جديد', self::KIND_RENEWAL => 'تجديد', self::KIND_UPGRADE => 'انتقال لباقة أعلى'];

    protected $table = 'gym_memberships';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['sessions_used' => 0, 'freeze_days_used' => 0, 'freezes_count' => 0, 'signup_fee' => 0, 'discount' => 0, 'credit_applied' => 0, 'kind' => 'new'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'price' => 'decimal:3',
            'signup_fee' => 'decimal:3',
            'discount' => 'decimal:3',
            'credit_applied' => 'decimal:3',
            'total' => 'decimal:3',
            'plan_snapshot' => 'array',
            'activated_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'starts_on_activation' => 'boolean',
        ];
    }

    /**
     * Waiting for her first day (2026-12-10): a new member's paid membership starts when she is enrolled or first let in,
     * whichever comes first (MembershipService::startOnActivation); until then neither the clock starts nor ends it.
     */
    public function isWaiting(): bool
    {
        return $this->status === self::SCHEDULED && (bool) $this->starts_on_activation;
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id')->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_membership_id');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function freezes(): HasMany
    {
        return $this->hasMany(MembershipFreeze::class);
    }

    public function openFreeze(): HasOne
    {
        return $this->hasOne(MembershipFreeze::class)->whereNull('ended_on')->latestOfMany();
    }

    public function events(): HasMany
    {
        return $this->hasMany(MembershipEvent::class)->latest('id');
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('status', [self::ACTIVE, self::FROZEN, self::SCHEDULED]);
    }

    public function scopeExpiringWithin(Builder $query, int $days, ?CarbonImmutable $today = null): Builder
    {
        $today ??= CarbonImmutable::today();

        return $query->where('status', self::ACTIVE)
            ->whereBetween('ends_on', [$today->toDateString(), $today->addDays($days)->toDateString()]);
    }

    public function coversDate(CarbonImmutable $date): bool
    {
        return $date->betweenIncluded($this->starts_on, $this->ends_on);
    }

    /**
     * Does this period let the member in on `$date` (the club's day)? Its dates decide from 00:00, not the 00:10 job
     * that flips the statuses: a paid period whose start has come does, unless an earlier period of the member is
     * frozen (it waits for the resume, which moves it back); a period past its end date does not, whatever its status
     * still says. Frozen, pending, expired and cancelled periods never do.
     */
    public function grantsAccessOn(CarbonImmutable $date): bool
    {
        // Waiting for her first day: it opens the door whatever its provisional dates, and that entry starts it.
        if ($this->isWaiting()) {
            return true;
        }

        return $this->coversDate($date) && match ($this->status) {
            self::ACTIVE => true,
            self::SCHEDULED => ! $this->heldByFreeze(),
            default => false,
        };
    }

    /** An earlier period of the same member is frozen: this one cannot start before it resumes (and moves it back). */
    public function heldByFreeze(): bool
    {
        // Also behind an earlier period still waiting for her first day (2026-12-10): it starts after that one.
        return self::where('member_id', $this->member_id)->whereKeyNot($this->id)
            ->where(fn ($q) => $q->where('status', self::FROZEN)->orWhere(fn ($q) => $q->where('status', self::SCHEDULED)->where('starts_on_activation', true)))
            ->where('starts_on', '<', $this->starts_on)->exists();
    }

    /**
     * The plan's type decides the door and the classes (#70) for a period sold with that rule in its terms: every sale,
     * renewal and upgrade from #70 on writes plan_snapshot['type_enforced']. A period sold before has no such key and
     * keeps what it was sold with, the door and the classes whatever its type, until it ends. Nothing is rewritten.
     */
    public function enforcesPlanType(): bool
    {
        return ($this->plan_snapshot['type_enforced'] ?? false) === true;
    }

    /** «gym» and «combo» open the door any day of the period; «classes» only on a day with a class booked (the door checks). */
    public function opensDoorAnyDay(): bool
    {
        return ! $this->enforcesPlanType() || in_array($this->plan_snapshot['type'] ?? null, ['gym', 'combo'], true);
    }

    /** «classes» and «combo» book classes (within the plan's programs, when it lists them); «gym» does not. */
    public function booksClasses(): bool
    {
        return ! $this->enforcesPlanType() || in_array($this->plan_snapshot['type'] ?? null, ['classes', 'combo'], true);
    }

    /** A pass of N hours (plan_snapshot duration_unit «hour»): its one day, the door N hours from her first entry. */
    public function isHourPass(): bool
    {
        return ($this->plan_snapshot['duration_unit'] ?? null) === 'hour';
    }

    /** The hours of an hour pass (at least one). */
    public function passHours(): int
    {
        return max(1, (int) ($this->plan_snapshot['duration_value'] ?? 1));
    }

    public function hasSessionsLeft(): bool
    {
        return $this->sessions_total === null || $this->sessions_used < $this->sessions_total;
    }

    public function sessionsRemaining(): ?int
    {
        return $this->sessions_total === null ? null : max(0, $this->sessions_total - $this->sessions_used);
    }

    public function daysRemaining(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();

        return $this->ends_on->lt($today) ? 0 : (int) $today->diffInDays($this->ends_on) + 1;
    }

    public function totalDays(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }

    /** @return list<int> empty = every program */
    public function allowedProgramIds(): array
    {
        return array_map('intval', $this->plan_snapshot['program_ids'] ?? []);
    }
}
