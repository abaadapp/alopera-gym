<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A training session as the trainer logged it (ملف التدريب): the day, the exercises done (name, sets, reps, weight,
 * notes), the effort (1–10) and her notes (encrypted); the program version it followed, and the private session it
 * closed when it was one. One log per session.
 */
class TrainingLog extends Model
{
    use BelongsToTenant;

    protected $table = 'gym_training_logs';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['logged_on' => 'date', 'exercises' => 'array', 'effort' => 'integer', 'notes' => 'encrypted'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PtSession::class, 'pt_session_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(TrainingProgram::class, 'program_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
