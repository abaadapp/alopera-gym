<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a member's training program (ملف التدريب): its days, each with its exercises (name, sets, reps,
 * weight, rest, notes). Every save is a new version numbered for that member (TrainingService::newProgram); a saved
 * version is never changed, so an earlier program is never lost. The current program is the latest version.
 */
class TrainingProgram extends Model
{
    use BelongsToTenant;

    protected $table = 'gym_training_programs';

    protected $guarded = ['id', 'tenant_id'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('A training program version is never changed: save a new version.');
        });
    }

    protected function casts(): array
    {
        return ['days' => 'array', 'starts_on' => 'date', 'ends_on' => 'date'];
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
