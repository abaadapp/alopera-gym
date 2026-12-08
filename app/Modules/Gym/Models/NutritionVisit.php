<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A nutrition follow-up as the nutritionist recorded it (#290): the session it closed, the day's measurement and the
 * plan version saved with it (when any), her adherence score and notes (encrypted). One per session.
 */
class NutritionVisit extends Model
{
    use BelongsToTenant;

    protected $table = 'gym_nutrition_visits';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['notes' => 'encrypted', 'adherence' => 'integer'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PtSession::class, 'pt_session_id');
    }

    public function measurement(): BelongsTo
    {
        return $this->belongsTo(NutritionMeasurement::class, 'measurement_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(NutritionPlan::class, 'plan_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
