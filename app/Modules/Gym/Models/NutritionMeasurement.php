<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One measurement of a member (#290): every value optional, at least one written (NutritionService). */
class NutritionMeasurement extends Model
{
    use BelongsToTenant;

    /** The measured values, in the order the screens show them. */
    public const VALUES = ['weight_kg', 'body_fat_pct', 'muscle_kg', 'water_pct', 'visceral_fat', 'waist_cm', 'hip_cm', 'arm_cm', 'thigh_cm'];

    protected $table = 'gym_nutrition_measurements';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return array_fill_keys(self::VALUES, 'float') + ['measured_on' => 'date', 'note' => 'encrypted'];
    }

    /** Body mass index from this weight and her height (the assessment's): worked out when shown, never stored. */
    public function bmi(?float $heightCm): ?float
    {
        if (! $heightCm || ! $this->weight_kg) {
            return null;
        }

        return round($this->weight_kg / (($heightCm / 100) ** 2), 1);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
