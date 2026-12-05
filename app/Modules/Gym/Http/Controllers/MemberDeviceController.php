<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «تسجيل على الجهاز» for a new member: reception presses it, the door device adds the member and opens its screen for
 * the face, then for a finger (ZkPushCommands). The panel asks for the progress every few seconds while it runs.
 */
class MemberDeviceController extends Controller
{
    public function show(Member $member): JsonResponse
    {
        return response()->json($this->state($member));
    }

    public function store(Request $request, Member $member, ZkPushCommands $commands): JsonResponse
    {
        $data = $request->validate(['device_id' => ['required', 'integer', TenantRule::exists('gym_access_devices')]]);
        $device = ZkPushCommands::devicesFor($member)->firstWhere('id', (int) $data['device_id']);
        abort_unless($device instanceof AccessDevice, 422, 'هذا الجهاز لا يسجّل المشتركين.');

        $commands->enroll($device, $member, $request->user());

        return response()->json($this->state($member->refresh()));
    }

    private function state(Member $member): array
    {
        return [
            'enrolled' => $member->isEnrolled(),
            'pin' => ZkPushCommands::pinFor($member),
            'devices' => ZkPushCommands::devicesFor($member)->map(fn (AccessDevice $d) => ['id' => $d->id, 'name' => $d->name, 'online' => $d->isOnline()])->values(),
            'steps' => ZkPushCommands::progress($member),
        ];
    }
}
