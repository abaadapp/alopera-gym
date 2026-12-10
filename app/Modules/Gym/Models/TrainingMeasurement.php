<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One measurement or fitness test of a member (ملف التدريب): every value optional, at least one written
 * (TrainingService). Body measures are decimals; the tests (push-ups, plank, squats, cardio) and the heart rate are
 * whole numbers.
 */
class TrainingMeasurement extends Model
{
    use BelongsToTenant;

    /** The body measures, in the order the screens show them. */
    public const BODY = ['weight_kg', 'body_fat_pct', 'muscle_kg', 'chest_cm', 'waist_cm', 'hip_cm', 'arm_cm', 'thigh_cm'];

    /** The fitness tests and the resting heart rate: counts, seconds and minutes. */
    public const TESTS = ['resting_hr', 'pushups', 'plank_seconds', 'squats', 'cardio_minutes'];

    public const VALUES = [...self::BODY, ...self::TESTS];

    protected $table = 'gym_training_measurements';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return array_fill_keys(self::BODY, 'float') + array_fill_keys(self::TESTS, 'integer') + ['measured_on' => 'date', 'note' => 'encrypted'];
    }

    /** Body mass index from this weight and her height (the questionnaire's): worked out when shown, never stored. */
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
