<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The weekly roster that repeats (2026-12-09): this employee in this shift on this weekday, from a date (until one).
 * A change closes the old line and opens a new one, so what applied on any past day stays readable.
 */
class ShiftPattern extends Model
{
    use BelongsToTenant;

    protected $table = 'gym_shift_patterns';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'effective_from' => 'immutable_date', 'effective_to' => 'immutable_date'];
    }

    /** The lines in force on a date: its weekday, started, not ended. */
    public function scopeOnDate(Builder $query, CarbonInterface $date): Builder
    {
        $day = $date->toDateString();

        return $query->where('weekday', $date->dayOfWeek)
            ->whereDate('effective_from', '<=', $day)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day));
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
