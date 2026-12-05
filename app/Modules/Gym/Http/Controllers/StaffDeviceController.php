<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An owner or a user on the door devices, from their staff file: «ابدأ على الجهاز» adds them by their sign-in account
 * and opens the device's screen for the face, then for a finger, as for a member. Their reads then become their
 * attendance. The page asks for the progress every few seconds while a command runs.
 */
class StaffDeviceController extends Controller
{
    public function show(Employee $employee): JsonResponse
    {
        return response()->json($this->state($employee));
    }

    public function store(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse
    {
        $staff = $employee->user;
        abort_unless($staff !== null, 422, 'افتح لهذا الموظف حساب دخول أولًا: الحضور يُسجَّل لصاحب الحساب.');
        $data = $request->validate(['device_id' => ['required', 'integer', TenantRule::exists('gym_access_devices')]]);
        $device = ZkPushCommands::staffDevices($staff)->firstWhere('id', (int) $data['device_id']);
        abort_unless($device instanceof AccessDevice, 422, 'هذا الجهاز لا يسجّل الموظفين.');

        $commands->enrollStaff($device, $staff, $request->user());

        return response()->json($this->state($employee->refresh()));
    }

    private function state(Employee $employee): array
    {
        $staff = $employee->user;
        if (! $staff) {
            return ['has_account' => false, 'devices' => [], 'steps' => [], 'pin' => null, 'on_device' => false, 'members_only' => false];
        }
        $devices = ZkPushCommands::staffDevices($staff);

        return [
            'has_account' => true,
            'pin' => ZkPushCommands::staffPin($staff),
            'on_device' => ZkPushCommands::staffDevicePin($staff) !== null,
            'devices' => $devices->map(fn (AccessDevice $d) => ['id' => $d->id, 'name' => $d->name, 'online' => $d->isOnline()])->values(),
            // A gate device kept for members only: staff cannot be put on it until it admits staff too.
            'members_only' => $devices->isEmpty() && AccessDevice::where('driver', 'zkteco_push')->where('is_active', true)->where('purpose', 'members')->exists(),
            'steps' => ZkPushCommands::staffProgress($staff),
        ];
    }
}
