<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A staff member on the door devices (owner's decision, 2026-12-05): «ابدأ على الجهاز» in her file — the device adds her
 * and opens its screen for the face, then for a finger — so her punches become attendance. Only for an employee with a
 * sign-in account (attendance is the account's) whose service has not ended. The page asks for progress every few
 * seconds while a command runs.
 */
class StaffDeviceController extends Controller
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function show(Employee $employee): JsonResponse
    {
        $account = $this->accountOf($employee);

        return response()->json($account ? $this->state($employee, $account) : ['account' => false]);
    }

    public function store(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        $account = $this->accountOf($employee);
        abort_unless($account instanceof User, 422, 'لا يوجد حساب دخول لهذا الموظف.');
        abort_if($employee->refresh()->status === 'terminated', 422, 'خدمة هذا الموظف منتهية.');
        $data = $request->validate(['device_id' => ['required', 'integer', TenantRule::exists('gym_access_devices')]]);
        $device = ZkPushCommands::staffDevicesFor($employee->branch_id)->firstWhere('id', (int) $data['device_id']);
        abort_unless($device instanceof AccessDevice, 422, 'هذا الجهاز لا يسجّل الموظفين.');

        $commands->enrollStaff($device, $account, $request->user());

        return response()->json($this->state($employee, $account));
    }

    /** «إعادة تعيين البصمة»: her face, her finger or both taken again over the old ones. */
    public function reenroll(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        $account = $this->accountOf($employee);
        abort_unless($account instanceof User, 422, 'لا يوجد حساب دخول لهذا الموظف.');
        abort_if($employee->refresh()->status === 'terminated', 422, 'خدمة هذا الموظف منتهية.');
        $data = $request->validate([
            'device_id' => ['required', 'integer', TenantRule::exists('gym_access_devices')],
            'part' => ['required', 'in:'.implode(',', array_keys(DeviceCommand::RESET_PARTS))],
        ]);
        $device = ZkPushCommands::staffDevicesFor($employee->branch_id)->firstWhere('id', (int) $data['device_id']);
        abort_unless($device instanceof AccessDevice, 422, 'هذا الجهاز لا يسجّل الموظفين.');

        $commands->reenrollStaff($device, $account, $data['part'], $request->user());

        return response()->json($this->state($employee, $account));
    }

    /**
     * Send again what the door should do for them now: stop them when their service has ended, let them in otherwise
     * (a suspend or resume that failed, ran out of time, or never reached a device).
     */
    public function access(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        $account = $this->accountOf($employee);
        abort_unless($account instanceof User, 422, 'لا يوجد حساب دخول لهذا الموظف.');
        $sent = $commands->setStaffAccess($account, $employee->branch_id, $employee->refresh()->status === 'terminated', $request->user());
        abort_if($sent->isEmpty(), 422, 'الموظف غير مسجّل على جهاز بوابة.');

        return response()->json($this->state($employee, $account));
    }

    private function accountOf(Employee $employee): ?User
    {
        return $employee->user_id ? User::ofTenant($this->tenants->id())->find($employee->user_id) : null;
    }

    private function state(Employee $employee, User $account): array
    {
        return [
            'account' => true,
            'ended' => $employee->status === 'terminated',
            'on_device' => ZkPushCommands::staffOnDevice($account),
            'suspended' => ZkPushCommands::staffSuspended($account),
            // What each door device did with the last suspend or resume: waiting, done, failed.
            'access' => ZkPushCommands::staffAccessProgress($account),
            'account_active' => (bool) $account->is_active,
            'pin' => ZkPushCommands::staffPinFor($account),
            'devices' => ZkPushCommands::staffDevicesFor($employee->branch_id)->map(fn (AccessDevice $d) => ['id' => $d->id, 'name' => $d->name, 'online' => $d->isOnline()])->values(),
            'steps' => ZkPushCommands::staffProgress($account),
        ];
    }
}
