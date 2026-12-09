<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shift not needed on a date, or the whole club closed (no shift: Eid, a holiday) — 2026-12-09. */
class ShiftClosure extends Model
{
    use BelongsToTenant;

    protected $table = 'gym_shift_closures';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['date' => 'immutable_date'];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
