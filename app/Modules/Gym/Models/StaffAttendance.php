<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use App\Core\Tenancy\OwnedByBranch;
use App\Models\User;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffAttendance extends Model implements BranchOwned
{
    use BelongsToTenant, OwnedByBranch;

    protected $table = 'gym_staff_attendances';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * A row written with only the account (older code, imports, the demo) is given the account's employee file, so
     * whatever reads by file (2026-12-08) still sees it.
     */
    protected static function booted(): void
    {
        static::creating(function (self $row) {
            if ($row->employee_id === null && $row->user_id !== null) {
                $row->employee_id = \App\Modules\Payroll\Models\Employee::where('user_id', $row->user_id)->value('id');
            }
        });
    }

    protected function casts(): array
    {
        return ['clock_in_at' => 'datetime', 'clock_out_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The employee file the attendance is for (2026-12-08); null only for an account with no file, such as the owner. */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Whose attendance, in the club's words: the employee file's name, else the account's. */
    public function personName(): string
    {
        return $this->employee?->name ?? $this->user?->staffName() ?? '—';
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AccessDevice::class, 'access_device_id');
    }
}
