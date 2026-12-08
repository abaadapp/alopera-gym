<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's first nutrition assessment (#290), one per member, edited when needed. Not Auditable: the audit log gets
 * the event only (NutritionService), never her health values. Free health text is encrypted at rest.
 */
class NutritionProfile extends Model
{
    use BelongsToTenant;

    public const GOALS = ['lose', 'gain', 'muscle', 'health', 'medical', 'pregnancy'];

    public const CONDITIONS = ['diabetes', 'blood_pressure', 'thyroid', 'pcos', 'anemia', 'cholesterol', 'colon', 'other'];

    public const ACTIVITY = ['sedentary', 'light', 'moderate', 'high'];

    public const EATING_OUT = ['rarely', 'weekly', 'daily'];

    /** The free health text, encrypted in the database. */
    public const ENCRYPTED = ['goal_note', 'conditions_other', 'medications', 'supplements', 'allergies', 'avoided_foods', 'work_pattern', 'sugars', 'notes'];

    protected $table = 'gym_nutrition_profiles';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return array_fill_keys(self::ENCRYPTED, 'encrypted') + [
            'conditions' => 'array',
            'sleep_hours' => 'float',
            'water_liters' => 'float',
            'height_cm' => 'float',
            'meals_per_day' => 'integer',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
