<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One movement of a member's loyalty points (LoyaltyService). */
class LoyaltyEntry extends Model
{
    use BelongsToTenant;

    public const KINDS = ['earn' => 'اكتساب', 'redeem' => 'استبدال', 'expire' => 'انتهاء صلاحية', 'reverse' => 'إلغاء نقاط فاتورة', 'adjust' => 'تعديل يدوي'];

    protected $table = 'gym_loyalty_entries';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['points' => 'integer', 'remaining' => 'integer', 'expires_on' => 'immutable_date'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
