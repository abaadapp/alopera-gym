<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's training questionnaire (ملف التدريب): her goal, level, health history and what to avoid, one per member,
 * edited when needed. Not Auditable: the audit log gets the event only (TrainingService), never her health values.
 * Free health text is encrypted at rest, as in the nutrition file.
 */
class TrainingProfile extends Model
{
    use BelongsToTenant;

    public const GOALS = ['weight_loss', 'muscle_gain', 'fitness', 'strength', 'flexibility', 'rehab', 'other'];

    public const LEVELS = ['beginner', 'intermediate', 'advanced'];

    public const CONDITIONS = ['heart', 'blood_pressure', 'diabetes', 'asthma', 'joints', 'back', 'pregnancy', 'postpartum', 'other'];

    /** The free health text, encrypted in the database. */
    public const ENCRYPTED = ['goal_note', 'experience', 'injuries', 'surgeries', 'conditions_other', 'medications', 'clearance_note', 'limitations', 'notes'];

    protected $table = 'gym_training_profiles';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return array_fill_keys(self::ENCRYPTED, 'encrypted') + [
            'conditions' => 'array',
            'doctor_clearance' => 'boolean',
            'days_per_week' => 'integer',
            'height_cm' => 'float',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
