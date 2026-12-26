<?php

namespace App\Modules\Finance\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One amount the bank paid in, as its statement says it. DeviceDeposits keeps the rules. */
class RevenueDeviceDeposit extends Model
{
    use BelongsToTenant;

    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const DISPUTED = 'disputed';

    /** Paid into the account, but not by a machine. */
    public const IGNORED = 'ignored';

    protected $fillable = ['revenue_device_id', 'merchant_account', 'posted_on', 'amount', 'description', 'fingerprint'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['posted_on' => 'immutable_date', 'amount' => 'decimal:3', 'checked_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(RevenueDevice::class, 'revenue_device_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
