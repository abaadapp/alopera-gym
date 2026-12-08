<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The member on the door devices (ZkPushCommands): «ابدأ على الجهاز» for a new member — the device adds them and opens
 * its screen for the face, then for a finger — and «إيقاف مؤقت» / «إعادة التفعيل», which refuse or let in a member kept
 * on the device with their prints. The panel asks for the progress every few seconds while a command runs.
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

    /** «إعادة تعيين البصمة»: the face, the finger or both taken again over the old ones, on a device the member is on. */
    public function reenroll(Request $request, Member $member, ZkPushCommands $commands): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer', TenantRule::exists('gym_access_devices')],
            'part' => ['required', 'in:'.implode(',', array_keys(DeviceCommand::RESET_PARTS))],
        ]);
        $device = ZkPushCommands::devicesFor($member)->firstWhere('id', (int) $data['device_id']);
        abort_unless($device instanceof AccessDevice, 422, 'هذا الجهاز لا يسجّل المشتركين.');

        $commands->reenroll($device, $member, $data['part'], $request->user());

        return response()->json($this->state($member->refresh()));
    }

    /** «حذف من الجهاز»: the member, with their face and finger, deleted from every door device they are on. */
    public function remove(Request $request, Member $member, ZkPushCommands $commands): JsonResponse
    {
        $commands->remove($member, $request->user());

        return response()->json($this->state($member->refresh()));
    }

    /** «إلغاء الحذف»: what of the removal still waits for a device is not sent; the member stays as they were. */
    public function cancelRemove(Request $request, Member $member, ZkPushCommands $commands): JsonResponse
    {
        $commands->cancelRemoval($member, $request->user());

        return response()->json($this->state($member->refresh()));
    }

    /** «إيقاف مؤقت» or «إعادة التفعيل» on the door devices. */
    public function access(Request $request, Member $member, ZkPushCommands $commands): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:suspend,resume']]);
        $commands->setAccess($member, $data['action'] === 'suspend', $request->user());

        return response()->json($this->state($member->refresh()));
    }

    private function state(Member $member): array
    {
        return [
            'enrolled' => $member->isEnrolled(),
            // Only a member with a paid membership that has not ended may have their prints taken.
            'eligible' => $member->hasPaidMembership(),
            'ineligible_reason' => $member->hasPaidMembership() ? null : Member::NO_MEMBERSHIP_TO_ENROLL,
            'on_device' => ZkPushCommands::devicePin($member) !== null,
            'suspended' => $member->isDeviceSuspended(),
            'access' => ZkPushCommands::accessProgress($member),
            'pin' => ZkPushCommands::pinFor($member),
            'devices' => ZkPushCommands::devicesFor($member)->map(fn (AccessDevice $d) => ['id' => $d->id, 'name' => $d->name, 'online' => $d->isOnline()])->values(),
            'steps' => ZkPushCommands::progress($member),
            'removal' => ZkPushCommands::removalProgress('member_id', $member->id),
        ];
    }
}
