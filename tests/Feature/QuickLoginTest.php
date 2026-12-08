<?php

namespace Tests\Feature;

use App\Core\Auth\QuickLogin;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * TEMPORARY one-tap sign-in (#282): the buttons show only in a browser the owner unlocked, carry no password, sign in
 * only as the owner's own active staff, are recorded, and stop with the unlock's end, her password change or the switch.
 */
class QuickLoginTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** The owner unlocks the browser from her menu: the cookie value it keeps. */
    private function unlock(User $owner): string
    {
        $response = $this->actingAs($owner)->post(route('club.account.quick-login.unlock'))->assertRedirect()->assertSessionHas('success');
        $cookie = $response->getCookie(QuickLogin::COOKIE);
        $this->assertNotNull($cookie, 'the unlock is a cookie on this browser');
        $this->assertTrue($cookie->isHttpOnly());
        auth()->logout();

        return (string) $cookie->getValue();
    }

    public function test_a_visitor_sees_no_buttons_and_cannot_sign_in_by_id(): void
    {
        $club = $this->club();
        $trainer = $this->staff($club, 'trainer');

        $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('quick', null));
        $this->post(route('login.quick', $trainer->id))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_in_the_owners_unlocked_browser_one_tap_signs_in_as_a_staff_member_and_is_recorded(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $trainer = $this->staff($club, 'trainer', ['name' => 'ريم']);
        $value = $this->unlock($owner);

        $this->withCookie(QuickLogin::COOKIE, $value)->get(route('login'))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('quick.0.id', $owner->id) // the owner first
            ->where('quick', fn ($rows) => collect($rows)->contains(fn ($r) => $r['id'] === $trainer->id && $r['name'] === 'ريم'))
            ->where('quick', fn ($rows) => collect($rows)->every(fn ($r) => array_keys($r) === ['id', 'name', 'role'])));

        $this->withCookie(QuickLogin::COOKIE, $value)->post(route('login.quick', $trainer->id))->assertRedirect(route($trainer->homeRoute()));
        $this->assertAuthenticatedAs($trainer);
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.quick_login', 'subject_id' => $trainer->id]);
    }

    public function test_only_the_owner_unlocks_and_only_her_own_active_staff_are_reachable(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $reception = $this->staff($club, 'reception');
        $this->actingAs($reception)->post(route('club.account.quick-login.unlock'))->assertForbidden();
        auth()->logout();

        $value = $this->unlock($owner);
        $other = $this->staff($this->club('Other'), 'trainer');
        $inactive = $this->staff($club, 'trainer', ['is_active' => false]);
        foreach ([$other, $inactive] as $user) {
            $this->withCookie(QuickLogin::COOKIE, $value)->post(route('login.quick', $user->id))->assertRedirect(route('login'));
            $this->assertGuest();
        }
    }

    public function test_the_unlock_ends_after_thirty_days_with_a_password_change_and_with_the_switch(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $trainer = $this->staff($club, 'trainer');

        $value = $this->unlock($owner);
        $this->travel(QuickLogin::DAYS + 1)->days();
        $this->withCookie(QuickLogin::COOKIE, $value)->get(route('login'))->assertInertia(fn (Assert $p) => $p->where('quick', null));
        $this->travelBack();

        $value = $this->unlock($owner);
        $owner->forceFill(['password' => 'a-new-password'])->save();
        $this->withCookie(QuickLogin::COOKIE, $value)->post(route('login.quick', $trainer->id))->assertRedirect(route('login'));
        $this->assertGuest();

        $value = $this->unlock($owner->fresh());
        config(['gym.quick_login' => false]);
        $this->withCookie(QuickLogin::COOKIE, $value)->get(route('login'))->assertInertia(fn (Assert $p) => $p->where('quick', null));
        $this->withCookie(QuickLogin::COOKIE, $value)->post(route('login.quick', $trainer->id))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_every_kind_of_staff_without_an_account_gets_a_preview_button_made_on_first_tap(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->staff($club, 'reception'); // a real account: reception has no preview button
        $value = $this->unlock($owner);

        $roles = null;
        $this->withCookie(QuickLogin::COOKIE, $value)->get(route('login'))->assertOk()->assertInertia(function (Assert $p) use (&$roles) {
            $roles = collect($p->toArray()['props']['quickRoles']);
        });
        $keys = $this->asTenant($club, fn () => Role::whereIn('id', $roles->pluck('id'))->pluck('key')->all());
        $this->assertContains('trainer', $keys);
        $this->assertContains('nutritionist', $keys);
        $this->assertNotContains('reception', $keys);
        $this->assertNotContains('owner', $keys);

        $trainerRole = $this->asTenant($club, fn () => Role::where('key', 'trainer')->value('id'));
        $this->withCookie(QuickLogin::COOKIE, $value)->post(route('login.quick.role', $trainerRole))->assertRedirect(route('club.trainer'));
        $preview = auth()->user();
        $this->assertSame($club->id, $preview->tenant_id);
        $this->assertSame('trainer', $preview->role->key);
        $this->assertStringEndsWith('@'.QuickLogin::PREVIEW_DOMAIN, $preview->email);
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.quick_login', 'subject_id' => $preview->id]);
        auth()->logout();

        // Tapped again: the same account, and the role keeps its preview button (not listed as a real account).
        $this->withCookie(QuickLogin::COOKIE, $value)->post(route('login.quick.role', $trainerRole));
        $this->assertSame($preview->id, auth()->id());
        $this->assertSame(1, User::where('email', $preview->email)->count());
        auth()->logout();
        $this->withCookie(QuickLogin::COOKIE, $value)->get(route('login'))->assertInertia(fn (Assert $p) => $p
            ->where('quick', fn ($rows) => collect($rows)->doesntContain('id', $preview->id))
            ->where('quickRoles', fn ($rows) => collect($rows)->contains('id', $trainerRole)));

        // Nothing for a visitor (no unlock cookie), nor for the owner role, nor another club's role.
        $this->defaultCookies = [];
        $this->post(route('login.quick.role', $trainerRole))->assertRedirect(route('login'));
        $ownerRole = $this->asTenant($club, fn () => Role::where('key', 'owner')->value('id'));
        $otherRole = ($other = $this->club('Other')) ? $this->asTenant($other, fn () => Role::where('key', 'trainer')->value('id')) : null;
        foreach ([$ownerRole, $otherRole] as $role) {
            $this->withCookie(QuickLogin::COOKIE, $value)->post(route('login.quick.role', $role))->assertRedirect(route('login'));
            $this->assertGuest();
        }
    }

    public function test_the_owners_menu_knows_whether_this_browser_is_unlocked_and_can_hide_it(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->actingAs($owner)->get(route('club.account.show'))->assertInertia(fn (Assert $p) => $p->where('auth.quick_login', false));
        $value = $this->unlock($owner);
        $this->actingAs($owner)->withCookie(QuickLogin::COOKIE, $value)->get(route('club.account.show'))->assertInertia(fn (Assert $p) => $p->where('auth.quick_login', true));
        $this->actingAs($owner)->withCookie(QuickLogin::COOKIE, $value)->delete(route('club.account.quick-login.lock'))->assertCookieExpired(QuickLogin::COOKIE);

        $this->actingAs($this->staff($club, 'trainer'))->get(route('club.trainer'))->assertInertia(fn (Assert $p) => $p->where('auth.quick_login', null));
    }
}
