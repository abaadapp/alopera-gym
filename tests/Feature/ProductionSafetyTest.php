<?php

namespace Tests\Feature;

use App\Core\Auth\DemoAccounts;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AloperaDemoSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** The published demo credentials must never open a production system. */
class ProductionSafetyTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function asProduction(): void
    {
        $this->app['env'] = 'production';
        // Laravel only skips CSRF checks when env is "testing"; that check is not what is under test here.
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    public function test_reserved_demo_domains_are_recognised(): void
    {
        foreach (['owner@alopera.test', 'a@b.example', 'x@sub.example.com', 'X@EXAMPLE.ORG', 'u@host.localhost', 'u@y.invalid'] as $email) {
            $this->assertTrue(DemoAccounts::isReservedEmail($email), $email);
        }
        foreach (['owner@alopera.om', 'a@gmail.com', 'a@test.com', 'a@myexample.com', 'not-an-email', ''] as $email) {
            $this->assertFalse(DemoAccounts::isReservedEmail($email), $email);
        }
    }

    public function test_demo_staff_credentials_are_refused_in_production(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $owner->forceFill(['email' => 'owner@alopera.test'])->save();

        // Works locally…
        $this->post(route('login.store'), ['email' => 'owner@alopera.test', 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($owner);
        $this->post(route('logout'));

        // …but never in production, even with the right password.
        $this->asProduction();
        $this->post(route('login.store'), ['email' => 'owner@alopera.test', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.demo_blocked']);
    }

    public function test_demo_platform_admin_is_refused_in_production(): void
    {
        $admin = new User(['name' => 'Admin', 'email' => 'admin@alopera.test', 'password' => 'password']);
        $admin->forceFill(['is_platform_admin' => true])->save();

        $this->asProduction();
        $this->post(route('login.store'), ['email' => 'admin@alopera.test', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_demo_member_cannot_sign_in_to_the_portal_in_production(): void
    {
        $club = $this->club();
        $this->member($club, ['email' => 'member@alopera.test', 'password' => 'password1']);

        $this->asProduction();
        $this->post(route('portal.login.store', ['club' => $club->slug]), ['login' => 'member@alopera.test', 'password' => 'password1'])
            ->assertSessionHasErrors('login');
        $this->assertGuest('member');
    }

    public function test_demo_seeder_refuses_to_run_in_production(): void
    {
        $this->asProduction();
        $this->artisan('db:seed', ['--class' => AloperaDemoSeeder::class, '--force' => true]);

        $this->assertSame(0, User::count());
        $this->assertSame(0, Tenant::count());
    }

    public function test_the_install_command_enforces_production_rules_and_sets_up_one_gym(): void
    {
        $this->asProduction();
        $install = fn (array $owner) => $this->artisan('gym:install', ['--name' => 'Alopera Gym', '--slug' => 'alopera', '--owner-name' => 'صاحب النشاط'] + $owner);

        $install(['--owner-email' => 'owner@alopera.test', '--owner-password' => 'Str0ng-Passw0rd!'])->assertFailed();
        $install(['--owner-email' => 'owner@alopera.om', '--owner-password' => 'password'])->assertFailed();
        $this->assertSame(0, User::count());

        Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
        $install(['--owner-email' => 'owner@alopera.om', '--owner-password' => 'Str0ng-Passw0rd!'])->assertSuccessful();
        $gym = Tenant::sole();
        $this->assertSame(['alopera', Tenant::STATUS_ACTIVE], [$gym->slug, $gym->status]);
        $this->assertTrue($this->owner($gym)->is(User::where('email', 'owner@alopera.om')->sole()));

        // One gym per installation: a second run changes nothing.
        $this->artisan('gym:install', ['--name' => 'Other', '--owner-name' => 'X', '--owner-email' => 'x@other.om', '--owner-password' => 'Str0ng-Passw0rd!'])->assertFailed();
        $this->assertSame(1, Tenant::count());
    }

    public function test_reserved_emails_cannot_be_given_to_new_accounts_in_production(): void
    {
        $club = $this->club();
        $this->asProduction();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);

        $this->actingAs($this->owner($club))
            ->post(route('club.users.store'), ['name' => 'X', 'email' => 'x@alopera.test', 'role_id' => $this->owner($club)->role_id, 'password' => 'Str0ng-Passw0rd!'])
            ->assertSessionHasErrors('email');
    }

    /** The owner's decision (2026-12-10): a staff password needs 8 characters and nothing more, even 12345678. */
    public function test_a_staff_account_takes_a_simple_password_in_production(): void
    {
        $club = $this->club();
        $this->asProduction();

        $this->actingAs($this->owner($club))
            ->post(route('club.users.store'), ['name' => 'رقية', 'email' => 'ruqaya.real@alopera.om', 'role_id' => $this->owner($club)->role_id, 'password' => '12345678'])
            ->assertSessionHasNoErrors();
        $this->post(route('logout'));

        $this->post(route('login'), ['email' => 'ruqaya.real@alopera.om', 'password' => '12345678'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs(User::where('email', 'ruqaya.real@alopera.om')->sole());

        // Shorter than 8 is still refused.
        $this->actingAs($this->owner($club))
            ->post(route('club.users.store'), ['name' => 'X', 'email' => 'x.short@alopera.om', 'role_id' => $this->owner($club)->role_id, 'password' => '1234567'])
            ->assertSessionHasErrors('password');
    }

    public function test_preflight_blocks_a_release_with_usable_demo_accounts_and_can_deactivate_them(): void
    {
        $club = $this->club();
        $demo = $this->owner($club);
        $demo->forceFill(['email' => 'owner@alopera.test'])->save();
        $real = $this->staff($club, 'manager', ['email' => 'manager@alopera.om']);
        config(['app.debug' => false, 'app.url' => 'https://app.alopera.om', 'session.secure' => true, 'session.encrypt' => true, 'queue.default' => 'database']);

        // The gate also wants public/storage linked; a fresh checkout (CI) does not have the link yet.
        if (! file_exists(public_path('storage'))) {
            $this->artisan('storage:link')->assertSuccessful();
            $this->beforeApplicationDestroyed(fn () => unlink(public_path('storage')));
        }

        // Locally the demo rows are expected and never touched.
        $this->artisan('platform:preflight', ['--deactivate-demo' => true])->assertFailed();
        $this->assertTrue($demo->fresh()->is_active);

        $this->app['env'] = 'production';
        $this->artisan('platform:preflight')->expectsOutputToContain('No active demo staff accounts')->assertFailed();

        $this->artisan('platform:preflight', ['--deactivate-demo' => true])->expectsOutputToContain('Deactivated 1 demo account(s).')->assertSuccessful();
        $this->assertFalse($demo->fresh()->is_active);
        $this->assertTrue($real->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['event' => 'platform.demo_deactivated']);
        $this->artisan('platform:preflight')->assertSuccessful();
    }
}
