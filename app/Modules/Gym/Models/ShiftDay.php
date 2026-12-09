<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use App\Core\Tenancy\OwnedByBranch;
use App\Models\User;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One employee in one shift on one date (2026-12-09), with the times planned that day copied in: a later change to the
 * shift or the roster never rewrites how a past day reads. Generated from the roster (source pattern), or set by
 * management (manual), a swap, or an approved emergency request.
 */
class ShiftDay extends Model implements BranchOwned
{
    use BelongsToTenant, OwnedByBranch;

    public const WORK = 'work';

    public const LEAVE = 'leave';

    public const CANCELLED = 'cancelled';

    public const PATTERN = 'pattern';

    public const MANUAL = 'manual';

    public const SWAP = 'swap';

    public const REQUEST = 'request';

    protected $table = 'gym_shift_days';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['status' => self::WORK, 'source' => self::PATTERN];

    protected function casts(): array
    {
        return ['date' => 'immutable_date'];
    }

    public function plannedStart(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->date->toDateString().' '.Shift::hm($this->starts_at), Shift::zone());
    }

    public function plannedEnd(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->date->toDateString().' '.Shift::hm($this->ends_at), Shift::zone());
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
