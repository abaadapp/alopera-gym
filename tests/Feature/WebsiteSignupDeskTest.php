<?php

namespace Tests\Feature;

use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Gym\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * QA batch 4a: a sign-up from the website that pays at the desk reaches the desk (WEB-01) — in the bell of whoever
 * sells memberships and on the reception screen until she is sold one —, «الدفع في الاستقبال» turned off is refused by
 * the server too, and without online payment the portal sends her to the desk before any form (WEB-02).
 */
class WebsiteSignupDeskTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function online(Tenant $club): void
    {
        Http::fake(['*/v1/intention/' => Http::response(['client_secret' => 'cs_abc', 'intention_order_id' => 9911], 201), '*' => Http::response([], 200)]);
        $this->asTenant($club, fn () => TenantIntegration::create([
            'provider' => 'paymob', 'is_enabled' => true, 'mode' => 'test',
            'credentials' => ['secret_key' => 'sk_test', 'public_key' => 'pk_test', 'hmac_secret' => 'h', 'integration_ids' => '111'],
        ]));
    }

    /** @param array<string, mixed> $overrides */
    private function signUp(Tenant $club, int $planId, array $overrides = [])
    {
        return $this->post(route('site.join.store', ['club' => $club->slug]), $overrides + [
            'membership_plan_id' => $planId, 'full_name' => 'نورة الكندية', 'phone' => '9123 4567',
            'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', 'accept_terms' => true, 'pay_now' => false,
        ] + $this->healthForm('no', true));
    }

    public function test_a_signup_paying_at_the_desk_alerts_who_sells_and_waits_on_the_reception_screen_until_sold(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25]);
        $reception = $this->staff($club, 'reception');
        $trainer = $this->staff($club, 'trainer');

        $this->signUp($club, $plan->id)->assertRedirect(route('portal.dashboard', ['club' => $club->slug]));
        $member = $this->asTenant($club, fn () => Member::where('phone', '96891234567')->firstOrFail());

        $alert = StaffNotification::withoutGlobalScopes()->where('user_id', $reception->id)->sole();
        $this->assertSame('website-signup:'.$member->id, $alert->key);
        $this->assertStringContainsString('نورة الكندية', $alert->text);
        $this->assertStringContainsString('الشهرية', $alert->text);
        $this->assertSame(route('club.members.show', $member), $alert->url);
        $this->assertSame(0, StaffNotification::withoutGlobalScopes()->where('user_id', $trainer->id)->count(), 'Only whoever sells memberships.');

        $this->post(route('portal.logout', ['club' => $club->slug]));
        $this->actingAs($reception)->get(route('club.reception'))->assertInertia(fn (AssertableInertia $p) => $p
            ->has('websiteSignups', 1)->where('websiteSignups.0.member_id', $member->id)->where('websiteSignups.0.member', 'نورة الكندية'));

        // Sold at the desk when she pays: off the list, and the alert is handled.
        $this->actingAs($reception)->post(route('club.memberships.store', $member), ['membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors();
        $this->actingAs($reception)->get(route('club.reception'))->assertInertia(fn (AssertableInertia $p) => $p->has('websiteSignups', 0));
        $this->assertNotNull($alert->fresh()->read_at);
    }

    public function test_an_online_signup_and_a_member_added_at_the_desk_are_not_listed_as_waiting(): void
    {
        $club = $this->club();
        $this->online($club);
        $plan = $this->plan($club, ['price' => 25]);
        $this->member($club, ['source' => 'website']);

        $this->signUp($club, $plan->id, ['pay_now' => true]);

        $this->post(route('portal.logout', ['club' => $club->slug]));
        $this->actingAs($this->owner($club))->get(route('club.reception'))->assertInertia(fn (AssertableInertia $p) => $p->has('websiteSignups', 0));
        $this->assertSame(0, StaffNotification::withoutGlobalScopes()->where('key', 'like', 'website-signup:%')->count());
    }

    public function test_pay_at_reception_turned_off_is_refused_by_the_server_while_online_payment_works(): void
    {
        $club = $this->club();
        $this->online($club);
        $club->update(['settings' => array_replace($club->settings ?? [], ['allow_pay_at_reception' => false])]);
        $plan = $this->plan($club, ['price' => 25]);

        $this->signUp($club, $plan->id)->assertSessionHasErrors('pay_now');
        $this->asTenant($club, fn () => $this->assertFalse(Member::where('phone', '96891234567')->exists(), 'Nothing is kept.'));
        $this->assertGuest('member');
    }

    public function test_without_online_payment_the_desk_stays_the_only_way_even_when_turned_off(): void
    {
        // The sign-up page offers the desk when online payment is off, whatever the setting (Join.tsx): so does the server.
        $club = $this->club();
        $club->update(['settings' => array_replace($club->settings ?? [], ['allow_pay_at_reception' => false])]);
        $plan = $this->plan($club, ['price' => 25]);

        $this->signUp($club, $plan->id)->assertSessionHasNoErrors()->assertRedirect(route('portal.dashboard', ['club' => $club->slug]));
    }

    public function test_without_online_payment_the_portal_says_to_renew_at_reception_before_any_form(): void
    {
        $club = $this->club();
        $member = $this->member($club, ['password' => 'secret123']);
        $this->plan($club);
        $this->actingAs($member, 'member');

        $this->get(route('portal.renew', ['club' => $club->slug]))->assertInertia(fn (AssertableInertia $p) => $p->component('Portal/Renew')->where('onlinePayments', false));
        $this->get(route('portal.dashboard', ['club' => $club->slug]))->assertInertia(fn (AssertableInertia $p) => $p->where('onlinePayments', false));

        $this->online($club);
        $this->get(route('portal.renew', ['club' => $club->slug]))->assertInertia(fn (AssertableInertia $p) => $p->where('onlinePayments', true));
    }
}
