<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a member's nutrition plan (#290). Every save is a new version numbered for that member
 * (NutritionService::newPlan); a saved version is never changed, so an earlier plan is never lost. The current plan is
 * the latest version.
 */
class NutritionPlan extends Model
{
    use BelongsToTenant;

    public const DEFAULT_MEALS = ['الفطور', 'سناك', 'الغداء', 'سناك', 'العشاء'];

    protected $table = 'gym_nutrition_plans';

    protected $guarded = ['id', 'tenant_id'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('A nutrition plan version is never changed: save a new version.');
        });
    }

    protected function casts(): array
    {
        return ['meals' => 'array', 'starts_on' => 'date', 'water_liters' => 'float'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
