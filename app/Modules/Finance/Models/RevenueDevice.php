<?php

namespace App\Modules\Finance\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A machine that takes money and has no API: known on the bank statement by the number its deposits start with.
 * A terminal takes the payments the system already records; a vending machine's money is revenue of its own.
 */
class RevenueDevice extends Model
{
    use Auditable, BelongsToTenant;

    public const TERMINAL = 'terminal';

    public const VENDING = 'vending';

    public const KINDS = [self::TERMINAL => 'جهاز دفع (فيزا)', self::VENDING => 'جهاز بيع (ثلاجة، قهوة…)'];

    protected $fillable = ['name', 'kind', 'merchant_account', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(RevenueDeviceDeposit::class);
    }
}
