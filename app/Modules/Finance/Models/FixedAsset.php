<?php

namespace App\Modules\Finance\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use App\Core\Tenancy\OwnedByBranch;
use App\Models\Branch;
use App\Models\User;
use App\Modules\Inventory\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A fixed asset of the club (2026-12-11): equipment or furniture, with its cost, supplier, warranty and maintenance
 * schedule. A register only: no depreciation and no journal entry (it was paid where it was bought). Its photo or
 * document lives on the private disk and is served through the file route only.
 */
class FixedAsset extends Model implements BranchOwned
{
    use Auditable, BelongsToTenant, OwnedByBranch;

    public const IN_SERVICE = 'in_service';

    public const UNDER_MAINTENANCE = 'under_maintenance';

    public const RETIRED = 'retired';

    public const STATUSES = [self::IN_SERVICE => 'في الخدمة', self::UNDER_MAINTENANCE => 'تحت الصيانة', self::RETIRED => 'مستبعد'];

    protected $guarded = ['id', 'tenant_id', 'number', 'file_path', 'file_name', 'file_mime', 'file_size', 'created_by', 'updated_by'];

    protected $attributes = ['status' => self::IN_SERVICE];

    protected function casts(): array
    {
        return [
            'cost' => 'decimal:3',
            'purchase_date' => 'immutable_date',
            'warranty_until' => 'immutable_date',
            'next_maintenance_on' => 'immutable_date',
            'retired_on' => 'immutable_date',
            'maintenance_interval_months' => 'integer',
            'file_size' => 'integer',
        ];
    }

    public function isRetired(): bool
    {
        return $this->status === self::RETIRED;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function maintenances(): HasMany
    {
        return $this->hasMany(FixedAssetMaintenance::class);
    }
}
