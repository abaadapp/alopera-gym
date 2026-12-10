<?php

namespace App\Modules\Payroll\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\SystemRoles;
use App\Models\User;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Payroll\Models\Employee;

/**
 * An employee's sign-in account opens her department's panel by itself: given the trainer or the nutritionist role
 * from the staff file, she is linked to her trainer record (the one on her file, else one made for her), so «لوحة
 * المدربة» shows her classes and clients and «التغذية» her subscribers. Nobody has to link her again from «المدربات».
 *
 * A new record stays off the website until the owner shows it (a name on the site is the owner's choice). Reception
 * and every other role need nothing: their panels follow the role alone. Another role later leaves the record as it
 * is (her history and commission stay hers).
 */
final class StaffPanelLink
{
    /** role key => Trainer::ROLES */
    private const SERVICE = [SystemRoles::TRAINER => 'trainer', SystemRoles::NUTRITIONIST => 'nutritionist'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function sync(Employee $employee): void
    {
        $user = $employee->user_id ? User::find($employee->user_id) : null;
        $service = self::SERVICE[$user?->role?->key ?? ''] ?? null;
        if (! $user || ! $service) {
            return;
        }

        $trainer = ($employee->trainer_id ? Trainer::withTrashed()->find($employee->trainer_id) : null)
            ?? Trainer::where('user_id', $user->id)->whereNotIn('id', Employee::whereNotNull('trainer_id')->whereKeyNot($employee->id)->pluck('trainer_id'))->first();
        $created = false;
        if (! $trainer) {
            $trainer = (new Trainer)->forceFill(['name' => $employee->name, 'phone' => $employee->phone, 'email' => $employee->email, 'branch_id' => $employee->branch_id ?? $user->branch_id, 'is_public' => false]);
            $created = true;
        }
        if ($trainer->trashed()) {
            $trainer->restore();
        }

        // One record per account: an older link of this account to another record is let go.
        Trainer::where('user_id', $user->id)->whereKeyNot($trainer->id ?? 0)->update(['user_id' => null]);
        $trainer->forceFill(['user_id' => $user->id, 'role' => $service, 'is_active' => true])->save();
        if ((int) $employee->trainer_id !== $trainer->id) {
            $employee->forceFill(['trainer_id' => $trainer->id])->save();
        }

        if ($created || $trainer->wasChanged()) {
            $this->audit->log('employee.panel_linked', $employee, ['trainer' => $trainer->id, 'role' => $service, 'created' => $created]);
        }
    }
}
