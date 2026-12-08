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
 * A staff member on the door devices (owner's decisions, 2026-12-05 and 2026-12-08): «ابدأ على الجهاز» in her file — the
 * device adds her and opens its screen for the face, then for a finger — so her punches become her attendance. For every
 * employee file whose service has not ended, with or without a sign-in account. The page asks for progress every few
 * seconds while a command runs.
 */
class StaffDeviceController extends Controller
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function show(Employee $employee): JsonResponse
    {
        return response()->json($this->state($employee));
    }

    public function store(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        abort_if($employee->refresh()->status === 'terminated', 422, 'خدمة هذا الموظف منتهية.');
        $data = $request->validate(['device_id' => ['required', 'integer', TenantRule::exists('gym_access_devices')]]);
        $device = ZkPushCommands::staffDevicesFor($employee->branch_id)->firstWhere('id', (int) $data['device_id']);
        abort_unless($device instanceof AccessDevice, 422, 'هذا الجهاز لا يسجّل الموظفين.');

        $commands->enrollStaff($device, $employee, $request->user());

        return response()->json($this->state($employee));
    }

    /** «إعادة تعيين البصمة»: her face, her finger or both taken again over the old ones. */
    public function reenroll(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        abort_if($employee->refresh()->status === 'terminated', 422, 'خدمة هذا الموظف منتهية.');
        $data = $request->validate([
            'device_id' => ['required', 'integer', TenantRule::exists('gym_access_devices')],
            'part' => ['required', 'in:'.implode(',', array_keys(DeviceCommand::RESET_PARTS))],
        ]);
        $device = ZkPushCommands::staffDevicesFor($employee->branch_id)->firstWhere('id', (int) $data['device_id']);
        abort_unless($device instanceof AccessDevice, 422, 'هذا الجهاز لا يسجّل الموظفين.');

        $commands->reenrollStaff($device, $employee, $data['part'], $request->user());

        return response()->json($this->state($employee));
    }

    /** «حذف من الجهاز»: she is deleted, with her face and finger, from every door device she is on — even after her service ended. */
    public function remove(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        $commands->removeStaff($employee->refresh(), $request->user());

        return response()->json($this->state($employee));
    }

    /** «إلغاء الحذف»: what of the removal still waits for a device is not sent; an ended service is stopped again. */
    public function cancelRemove(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        $commands->cancelRemoval($employee->refresh(), $request->user());

        return response()->json($this->state($employee));
    }

    /**
     * Send again what the door should do for them now: stop them when their service has ended, let them in otherwise
     * (a suspend or resume that failed, ran out of time, or never reached a device).
     */
    public function access(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        $sent = $commands->setStaffAccess($employee, $employee->refresh()->status === 'terminated', $request->user());
        abort_if($sent->isEmpty(), 422, 'الموظف غير مسجّل على جهاز بوابة.');

        return response()->json($this->state($employee));
    }

    private function state(Employee $employee): array
    {
        $account = $employee->user_id ? User::ofTenant($this->tenants->id())->find($employee->user_id) : null;

        return [
            'account' => $account !== null,
            'ended' => $employee->status === 'terminated',
            'on_device' => ZkPushCommands::staffOnDevice($employee),
            'suspended' => ZkPushCommands::staffSuspended($employee),
            // What each door device did with the last suspend or resume: waiting, done, failed.
            'access' => ZkPushCommands::staffAccessProgress($employee),
            'pin' => ZkPushCommands::staffPinFor($employee),
            'devices' => ZkPushCommands::staffDevicesFor($employee->branch_id)->map(fn (AccessDevice $d) => ['id' => $d->id, 'name' => $d->name, 'online' => $d->isOnline()])->values(),
            'steps' => ZkPushCommands::staffProgress($employee),
            'removal' => ZkPushCommands::removalProgress('employee_id', $employee->id),
        ];
    }
}
