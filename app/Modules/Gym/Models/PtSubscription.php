<?php

namespace App\Modules\Gym\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Finance\Models\Invoice;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PtSubscription extends Model
{
    use Auditable, BelongsToTenant;

    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const COMPLETED = 'completed';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    protected $table = 'gym_pt_subscriptions';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['sessions_used' => 0];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:3',
            'starts_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'activated_at' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(PtPackage::class, 'pt_package_id')->withTrashed();
    }

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(PtSession::class);
    }

    /**
     * The packages that count as a membership on $day (the club's today unless given; owner's decision, 2027-01-02):
     * personal training, paid, with sessions left and not past its last day. A nutrition follow-up does not count.
     */
    public function scopeCountsAsMembership(Builder $query, ?CarbonInterface $day = null): Builder
    {
        $date = ($day ?? now(app(TenantContext::class)->get()?->timezone ?: (string) config('app.timezone')))->toDateString();

        return $query->where('gym_pt_subscriptions.status', self::ACTIVE)
            ->whereDate('gym_pt_subscriptions.starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('gym_pt_subscriptions.expires_on')->orWhereDate('gym_pt_subscriptions.expires_on', '>=', $date))
            ->whereHas('package', fn ($q) => $q->where('service', '!=', 'nutrition'));
    }

    public function sessionsRemaining(): int
    {
        return max(0, $this->sessions_total - $this->sessions_used);
    }
}
