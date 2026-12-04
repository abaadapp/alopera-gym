<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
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

    public function test_a_new_member_is_listed_under_new_until_reception_activates_them(): void
    {
        $club = $this->club();
        $new = $this->member($club);
        $done = $this->member($club);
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

    public function test_both_prints_must_be_confirmed(): void
    {
        $club = $this->club();
        $member = $this->member($club);

        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1'])
            ->assertSessionHasErrors('fingerprint');

        $this->asTenant($club, fn () => $this->assertNull(Member::findOrFail($member->id)->enrolled_at));
    }

    public function test_it_is_given_once_and_keeps_the_first_confirmation(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $owner = $this->owner($club);
        $reception = $this->staff($club, 'reception');

        $this->actingAs($owner)->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])->assertSessionHas('success');
        $this->actingAs($reception)->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])->assertSessionHas('error');

        $this->asTenant($club, fn () => $this->assertSame($owner->id, (int) Member::findOrFail($member->id)->enrolled_by));
    }

    public function test_it_does_not_touch_the_membership_and_needs_the_permission(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $membership = $this->activeMembership($club, $member);
        $cashier = $this->staff($club, 'cashier');

        $this->actingAs($cashier)->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])->assertForbidden();

        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1']);
        $this->asTenant($club, fn () => $this->assertSame($membership->status, Membership::findOrFail($membership->id)->status));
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
