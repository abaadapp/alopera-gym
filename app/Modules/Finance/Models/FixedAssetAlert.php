<?php

namespace App\Modules\Finance\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An alert sent about a fixed asset: one per asset, kind, date and threshold, never repeated (as DocumentAlert).
 * Warranty: 30 and 7 days before it ends. Maintenance: 7 days before, on the day (0) and overdue (-1).
 */
class FixedAssetAlert extends Model implements BranchOwned
{
    use BelongsToTenant;

    public const WARRANTY = 'warranty';

    public const MAINTENANCE = 'maintenance';

    /** @var array<string, list<int>> each kind's thresholds, in days left (-1: overdue) */
    public const THRESHOLDS = [self::WARRANTY => [30, 7], self::MAINTENANCE => [7, 0, -1]];

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['due_on' => 'immutable_date', 'threshold' => 'integer', 'days_left' => 'integer'];
    }

    /** The branch of its asset. */
    public function owningBranchId(): ?int
    {
        return $this->asset?->owningBranchId();
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }
}
