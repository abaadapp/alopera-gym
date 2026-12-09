<?php

namespace App\Modules\Payroll\Models;

use App\Core\Support\Money;
use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use App\Core\Tenancy\OwnedByBranch;
use App\Models\Branch;
use App\Models\User;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftPattern;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\Shifts\RosterService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A member of staff's file. Salary and bank details are confidential (payroll.salaries); the bank numbers are
 * stored encrypted.
 */
class Employee extends Model implements BranchOwned
{
    use BelongsToTenant, OwnedByBranch;

    protected $table = 'gym_employees';

    protected $fillable = ['branch_id', 'job_title_id', 'user_id', 'trainer_id', 'name', 'phone', 'email', 'hired_at', 'status', 'basic_salary', 'allowances', 'payment_method', 'bank_name', 'iban', 'account_number', 'training_commission', 'nutrition_commission', 'notes'];

    protected $attributes = ['status' => 'active', 'basic_salary' => 0, 'payment_method' => 'bank'];

    public const STATUSES = ['active' => 'على رأس العمل', 'on_leave' => 'في إجازة', 'terminated' => 'انتهت الخدمة'];

    /** Fields only payroll.salaries may read or change. */
    public const CONFIDENTIAL = ['basic_salary', 'allowances', 'training_commission', 'nutrition_commission', 'payment_method', 'bank_name', 'iban', 'account_number'];

    /**
     * Attendance and door commands are the file's (2026-12-08). When a file is given a sign-in account — at creation or
     * later — what that account recorded before without a file comes to it, so nothing it punched drops out of the file,
     * the payroll or the reports, and a day it left open closes on its next punch. A change of status reaches her days
     * in the roster from tomorrow on (2026-12-09): on leave, her days are leave; her service ended, they are cancelled.
     */
    protected static function booted(): void
    {
        static::saved(function (self $employee) {
            if ($employee->user_id && ($employee->wasRecentlyCreated || $employee->wasChanged('user_id'))) {
                foreach ([StaffAttendance::class, DeviceCommand::class] as $model) {
                    $model::where('user_id', $employee->user_id)->whereNull('employee_id')->update(['employee_id' => $employee->id]);
                }
            }
            if ($employee->wasChanged('status')) {
                app(RosterService::class)->syncEmployeeStatus($employee);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'hired_at' => 'immutable_date',
            'basic_salary' => 'decimal:3',
            'training_commission' => 'decimal:2',
            'nutrition_commission' => 'decimal:2',
            'allowances' => 'array',
            'iban' => 'encrypted',
            'account_number' => 'encrypted',
        ];
    }

    public function jobTitle(): BelongsTo
    {
        return $this->belongsTo(JobTitle::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Her days in the shift roster (2026-12-09). */
    public function shiftDays(): HasMany
    {
        return $this->hasMany(ShiftDay::class);
    }

    /** Her lines in the weekly roster that repeats (2026-12-09). */
    public function shiftPatterns(): HasMany
    {
        return $this->hasMany(ShiftPattern::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class);
    }

    public function payrollItems(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    /** Her commission rate, in percent, for a package of this service. */
    public function commissionRate(string $service): string
    {
        return (string) ($service === 'nutrition' ? $this->nutrition_commission : $this->training_commission);
    }

    public function earnsCommission(): bool
    {
        return $this->trainer_id !== null && ((float) $this->training_commission > 0 || (float) $this->nutrition_commission > 0);
    }

    public function allowancesTotal(): string
    {
        return Money::add('0', ...array_map(fn ($a) => $a['amount'] ?? 0, $this->allowances ?? []));
    }
}
