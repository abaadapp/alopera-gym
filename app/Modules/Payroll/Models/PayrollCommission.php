<?php

namespace App\Modules\Payroll\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Gym\Models\PtSubscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One package's commission in a payroll line: what was paid, the rate, her share. A package earns it once. */
class PayrollCommission extends Model
{
    use BelongsToTenant;

    public const SERVICES = ['training' => 'تدريب شخصي', 'nutrition' => 'تغذية'];

    protected $table = 'gym_payroll_commissions';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['paid_on' => 'immutable_date', 'base' => 'decimal:3', 'rate' => 'decimal:2', 'amount' => 'decimal:3'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PayrollItem::class, 'payroll_item_id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(PtSubscription::class, 'pt_subscription_id');
    }
}
