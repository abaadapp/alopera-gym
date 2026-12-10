<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Services\MembershipService;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A new member comes once to have the face and the fingerprint taken on the door device. Until reception confirms it
 * (تفعيل المشترك) the member is listed under «الجدد»; the confirmation is given once, with both prints ticked, and
 * touches no membership.
 */
class MemberEnrollmentTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** A member with a paid membership: only such a member may have their prints taken. */
    private function paidMember(Tenant $club, array $attributes = []): Member
    {
        $member = $this->member($club, $attributes + ['enrolled' => false]);
        $this->activeMembership($club, $member);

        return $member->fresh();
    }

    public function test_a_new_member_is_listed_under_new_until_reception_activates_them(): void
    {
        $club = $this->club();
        $new = $this->paidMember($club);
        $done = $this->paidMember($club);
        $this->asTenant($club, fn () => Member::whereKey($done->id)->update(['enrolled_at' => now()]));
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->get(route('club.members.index', ['membership' => 'new']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('members.total', 1)->where('members.data.0.id', $new->id)->where('members.data.0.enrolled', false));

        $this->actingAs($reception)->post(route('club.members.enroll', $new), ['face' => '1', 'fingerprint' => '1'])
            ->assertSessionHas('success');

        $this->asTenant($club, function () use ($new, $reception) {
            $fresh = Member::findOrFail($new->id);
            $this->assertNotNull($fresh->enrolled_at);
            $this->assertSame($reception->id, (int) $fresh->enrolled_by);
        });
        $this->actingAs($reception)->get(route('club.members.index', ['membership' => 'new']))
            ->assertInertia(fn (Assert $page) => $page->where('members.total', 0));
    }

    public function test_no_prints_without_a_paid_membership_that_has_not_ended(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $club = $this->club();
        $owner = $this->owner($club);
        $device = $this->asTenant($club, function () {
            $device = new AccessDevice(['name' => 'جهاز البوابة', 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'serial_number' => 'AJE1260501144', 'purpose' => 'members', 'direction' => 'in']);
            $device->issueToken();
            $device->save();

            return $device;
        });

        $none = $this->member($club, ['enrolled' => false]);
        $unpaid = $this->member($club, ['enrolled' => false]);
        $this->asTenant($club, fn () => app(MembershipService::class)->sell($unpaid, $this->plan($club)));
        $expired = $this->member($club, ['enrolled' => false]);
        // Started on a day staff chose (yesterday), so it does not wait for her first day (2026-12-10) and runs out.
        $dayPlan = $this->plan($club, ['duration_value' => 1, 'duration_unit' => 'day']);
        $this->asTenant($club, function () use ($expired, $dayPlan) {
            $m = app(MembershipService::class)->sell($expired, $dayPlan, ['starts_on' => today()->subDay()->toDateString()]);
            app(PaymentService::class)->record($m->invoice()->first(), $m->total, 'cash');
        });
        $paid = $this->member($club, ['enrolled' => false]);

        $this->travel(3)->days();
        $this->asTenant($club, fn () => app(MembershipService::class)->runDailyTransitions());
        $this->activeMembership($club, $paid);

        foreach ([$none, $unpaid, $expired] as $member) {
            $this->actingAs($owner)->getJson(route('club.members.device-enrollment', $member))->assertJson(['eligible' => false]);
            $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])
                ->assertStatus(422)->assertJson(['message' => Member::NO_MEMBERSHIP_TO_ENROLL]);
            $this->actingAs($owner)->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])
                ->assertSessionHas('error', Member::NO_MEMBERSHIP_TO_ENROLL);
            $this->assertFalse($this->asTenant($club, fn () => Member::find($member->id)->isEnrolled()));
        }
        $this->asTenant($club, fn () => $this->assertSame(0, DeviceCommand::count()));

        $this->actingAs($owner)->getJson(route('club.members.device-enrollment', $paid))->assertJson(['eligible' => true]);
        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $paid), ['device_id' => $device->id])->assertOk();
        $this->actingAs($owner)->post(route('club.members.enroll', $paid), ['face' => '1', 'fingerprint' => '1'])->assertSessionHas('success');
    }

    public function test_both_prints_must_be_confirmed(): void
    {
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);

        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1'])
            ->assertSessionHasErrors('fingerprint');

        $this->asTenant($club, fn () => $this->assertNull(Member::findOrFail($member->id)->enrolled_at));
    }

    public function test_it_is_given_once_and_keeps_the_first_confirmation(): void
    {
        $club = $this->club();
        $member = $this->paidMember($club);
        $owner = $this->owner($club);
        $reception = $this->staff($club, 'reception');

        $this->actingAs($owner)->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])->assertSessionHas('success');
        $this->actingAs($reception)->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])->assertSessionHas('error');

        $this->asTenant($club, fn () => $this->assertSame($owner->id, (int) Member::findOrFail($member->id)->enrolled_by));
    }

    /** Her first day (owner's rule, 2026-12-10): enrolment starts what she bought waiting for it, from today. */
    public function test_it_starts_a_waiting_membership_and_needs_the_permission(): void
    {
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $membership = $this->activeMembership($club, $member);
        $this->assertSame(Membership::SCHEDULED, $membership->status);
        $cashier = $this->staff($club, 'cashier');

        $this->actingAs($cashier)->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])->assertForbidden();

        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1']);
        $this->asTenant($club, fn () => $this->assertSame([Membership::ACTIVE, today()->toDateString()], [Membership::findOrFail($membership->id)->status, Membership::findOrFail($membership->id)->starts_on->toDateString()]));
    }

    public function test_the_member_form_cannot_set_it(): void
    {
        $club = $this->club();

        $this->asTenant($club, function () {
            $this->expectException(MassAssignmentException::class);
            new Member(['enrolled_at' => now()]);
        });
    }
}
