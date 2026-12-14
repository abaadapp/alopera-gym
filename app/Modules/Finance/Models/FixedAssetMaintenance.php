<?php

namespace App\Modules\Finance\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One maintenance done on a fixed asset: when, what, what it cost (if anything), by whom, and who recorded it. */
class FixedAssetMaintenance extends Model implements BranchOwned
{
    use Auditable, BelongsToTenant;

    protected $guarded = ['id', 'tenant_id', 'recorded_by'];

    protected function casts(): array
    {
        return ['done_on' => 'immutable_date', 'cost' => 'decimal:3'];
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

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
