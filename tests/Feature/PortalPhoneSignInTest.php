<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\SignsInDevices;
use Tests\TestCase;

/**
 * The member portal is entered by the phone number alone, with no password (owner's decision, 2026-12-24): a member
 * registered at the desk signs in with her number, so does one who signed up on the website (asked no password), and
 * «remember me» keeps her signed in on that device. A number on no member's file, or a blocked member, is refused.
 */
class PortalPhoneSignInTest extends TestCase
{
    use BuildsClubs, RefreshDatabase, SignsInDevices;

    public function test_a_member_registered_at_the_desk_signs_in_with_her_number_alone(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $this->assertNull($member->fresh()->password, 'registered at the desk: no password');

        foreach ([substr($member->phone, -8), $member->phone, '+'.$member->phone] as $typed) {
            Auth::guard('member')->logout();
            $this->post(route('portal.login.store', ['club' => $club->slug]), ['login' => $typed])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertAuthenticatedAs($member->fresh(), 'member');
        }
        $this->get(route('portal.dashboard', ['club' => $club->slug]))->assertOk();
    }

    public function test_a_number_on_no_file_and_a_blocked_member_are_refused(): void
    {
        $club = $this->club();
        $blocked = $this->member($club);
        $this->asTenant($club, fn () => $blocked->forceFill(['status' => Member::BLOCKED])->save());

        $this->post(route('portal.login.store', ['club' => $club->slug]), ['login' => '99999999'])->assertSessionHasErrors('login');
        $this->assertGuest('member');
        $this->post(route('portal.login.store', ['club' => $club->slug]), ['login' => $blocked->phone])->assertSessionHasErrors('login');
        $this->assertGuest('member');
    }

    public function test_remember_me_keeps_a_member_without_a_password_signed_in_on_that_device(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $this->freshSignInLimits();
        $sid = null;
        $login = $this->hit($sid, 'POST', route('portal.login.store', ['club' => $club->slug]), ['login' => $member->phone, 'remember' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $cookie = (string) $login->getCookie(Auth::guard('member')->getRecallerName())?->getValue();
        $this->assertNotSame('', $cookie, 'a remember cookie is set');

        // A new session (the browser closed) with only the cookie: still her.
        $fresh = null;
        $this->hit($fresh, 'GET', route('portal.dashboard', ['club' => $club->slug]), cookies: [Auth::guard('member')->getRecallerName() => $cookie])->assertOk();
    }

    public function test_signing_up_on_the_website_asks_no_password_and_signs_her_in(): void
    {
        $club = $this->club();
        $plan = $this->plan($club);

        $this->post(route('site.join.store', ['club' => $club->slug]), [
            'membership_plan_id' => $plan->id, 'full_name' => 'سارة', 'phone' => '91234567', 'accept_terms' => true, 'pay_now' => false,
        ] + $this->healthForm('no', true))->assertRedirect()->assertSessionHasNoErrors();

        $member = $this->asTenant($club, fn () => Member::where('phone', '96891234567')->sole());
        $this->assertNull($member->password);
        $this->assertAuthenticatedAs($member, 'member');

        Auth::guard('member')->logout();
        $this->post(route('portal.login.store', ['club' => $club->slug]), ['login' => '91234567'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($member->fresh(), 'member');
    }
}
