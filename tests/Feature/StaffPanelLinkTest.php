<?php

namespace Tests\Feature;

use App\Core\Audit\AuditLogger;
use App\Models\Role;
use App\Models\User;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Services\StaffPanelLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The owner adds a staff member with a sign-in account in a department, and her panel works at once: a trainer's or a
 * nutritionist's account is linked to her trainer record by itself (the one on her file, else a new one kept off the
 * website), with nothing to link again from «المدربات».
 */
class StaffPanelLinkTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function role($club, string $key): Role
    {
        return $this->asTenant($club, fn () => Role::where('key', $key)->sole());
    }

    private function file(Role $role, string $email, array $extra = []): array
    {
        return $extra + ['name' => 'سارة', 'status' => 'active', 'payment_method' => 'cash', 'account_mode' => 'new', 'account_email' => $email, 'account_role_id' => $role->id,
            'account_password' => 'Strong-pass-42', 'account_password_confirmation' => 'Strong-pass-42'];
    }

    public function test_a_new_trainer_account_opens_her_panel_with_a_record_made_for_her(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.employees.store'), $this->file($this->role($club, 'trainer'), 'sara@x.test'))->assertSessionHasNoErrors();
        $user = User::where('email', 'sara@x.test')->sole();

        $this->asTenant($club, function () use ($user) {
            $trainer = Trainer::where('user_id', $user->id)->sole();
            $this->assertSame(['سارة', 'trainer', false], [$trainer->name, $trainer->role, (bool) $trainer->is_public]);
            $this->assertSame($trainer->id, Employee::where('user_id', $user->id)->value('trainer_id'));
        });
        $this->actingAs($user->fresh())->get(route('club.trainer'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('trainer.name', 'سارة'));
    }

    public function test_an_account_on_a_file_that_already_has_her_record_links_that_record_and_she_sees_her_subscribers(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        [$employee, $marwa] = $this->asTenant($club, function () {
            $marwa = Trainer::create(['name' => 'مروة', 'role' => 'nutritionist', 'is_active' => true, 'is_public' => true]);

            return [Employee::create(['name' => 'مروة', 'status' => 'active', 'trainer_id' => $marwa->id]), $marwa];
        });
        $this->asTenant($club, function () use ($club, $marwa) {
            $package = PtPackage::create(['name' => 'الباقة البرونزية', 'service' => 'nutrition', 'sessions_count' => 3, 'price' => '10.000', 'is_active' => true]);
            app(PaidSales::class)->pt($this->member($club, ['full_name' => 'نورة']), $package, $marwa, ['method' => 'cash']);
        });

        $form = $this->file($this->role($club, 'nutritionist'), 'marwa@x.test', ['name' => 'مروة', 'status' => 'active']);
        $this->actingAs($owner)->put(route('club.employees.update', $employee), $form)->assertSessionHasNoErrors();
        $user = User::where('email', 'marwa@x.test')->sole();

        $this->asTenant($club, fn () => $this->assertSame($user->id, $marwa->fresh()->user_id));
        $this->assertSame(1, $this->asTenant($club, fn () => Trainer::count()), 'her own record, not a second one');
        $this->actingAs($user->fresh())->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('linked', true)->where('subscriptions.data.0.member.name', 'نورة'));
    }

    public function test_reception_needs_no_record_and_a_role_changed_to_trainer_links_one(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.employees.store'), $this->file($this->role($club, 'reception'), 'rq@x.test', ['name' => 'رقية']))->assertSessionHasNoErrors();
        $user = User::where('email', 'rq@x.test')->sole();
        $this->assertSame(0, $this->asTenant($club, fn () => Trainer::count()));
        $this->actingAs($user)->get(route('club.reception'))->assertOk();

        $employee = $this->asTenant($club, fn () => Employee::where('user_id', $user->id)->sole());
        $this->actingAs($owner)->put(route('club.employees.access', $employee), ['role_id' => $this->role($club, 'trainer')->id, 'is_active' => true])->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame('رقية', Trainer::where('user_id', $user->id)->sole()->name));
    }

    /** مروة in the team (on the website, her clients on her record), as the owner made her before any account. */
    private function marwaWithAClient($club): Trainer
    {
        return $this->asTenant($club, function () use ($club) {
            $marwa = Trainer::create(['name' => 'مروة', 'phone' => '96891112222', 'role' => 'nutritionist', 'is_active' => true, 'is_public' => true]);
            $package = PtPackage::create(['name' => 'التغذية العامة', 'service' => 'nutrition', 'sessions_count' => 0, 'price' => '2.000', 'is_active' => true]);
            app(PaidSales::class)->pt($this->member($club, ['full_name' => 'نورة']), $package, $marwa, ['method' => 'cash']);

            return $marwa;
        });
    }

    public function test_a_nutritionist_file_without_her_record_finds_her_own_record_in_the_team_not_a_new_empty_one(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $marwa = $this->marwaWithAClient($club);

        // Her staff file names no record (the cause of «مشتركاتي» empty): her own is found by her phone.
        $form = $this->file($this->role($club, 'nutritionist'), 'marwa@x.test', ['name' => 'مروة العامرية', 'phone' => '91112222']);
        $this->actingAs($owner)->post(route('club.employees.store'), $form)->assertSessionHasNoErrors();
        $user = User::where('email', 'marwa@x.test')->sole();

        $this->assertSame([$marwa->id], $this->asTenant($club, fn () => Trainer::pluck('id')->all()), 'her own record, not a second one');
        $this->assertSame($user->id, $this->asTenant($club, fn () => $marwa->fresh()->user_id));
        $this->actingAs($user->fresh())->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('linked', true)->where('subscriptions.data.0.member.name', 'نورة'));
    }

    public function test_an_account_made_in_users_links_her_record_by_name(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $marwa = $this->marwaWithAClient($club);

        $this->actingAs($owner)->post(route('club.users.store'), [
            'name' => ' مروة ', 'email' => 'marwa@x.test', 'role_id' => $this->role($club, 'nutritionist')->id, 'password' => 'Strong-pass-42', 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $user = User::where('email', 'marwa@x.test')->sole();

        $this->assertSame($user->id, $this->asTenant($club, fn () => $marwa->fresh()->user_id));
        $this->actingAs($user->fresh())->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('subscriptions.data.0.member.name', 'نورة'));
    }

    public function test_an_empty_record_made_for_her_account_gives_way_to_her_own_and_two_alike_are_left_alone(): void
    {
        $club = $this->club();
        $marwa = $this->marwaWithAClient($club);
        $user = $this->staff($club, 'nutritionist', ['name' => 'مروة']);
        // What an earlier save did: a new record of her own, off the website, with nothing on it.
        $empty = $this->asTenant($club, fn () => Trainer::create(['name' => 'مروة', 'role' => 'nutritionist', 'is_active' => true, 'is_public' => false, 'user_id' => $user->id]));

        $this->asTenant($club, fn () => app(StaffPanelLink::class)->syncAccount($user, create: false));

        $this->asTenant($club, function () use ($marwa, $empty, $user) {
            $this->assertSame($user->id, $marwa->fresh()->user_id);
            $this->assertSame([null, false], [$empty->fresh()->user_id, (bool) $empty->fresh()->is_active], 'the empty one leaves the pickers');
        });
        $this->actingAs($user->fresh())->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('subscriptions.data.0.member.name', 'نورة'));

        // Two records of the same name and none by phone: nothing is guessed, and nothing is created by the repair.
        $duha = $this->staff($club, 'nutritionist', ['name' => 'ضحى']);
        $this->asTenant($club, function () use ($duha) {
            Trainer::create(['name' => 'ضحى', 'role' => 'nutritionist']);
            Trainer::create(['name' => 'ضحى', 'role' => 'nutritionist']);
            app(StaffPanelLink::class)->syncAccount($duha, create: false);
            $this->assertFalse(Trainer::where('user_id', $duha->id)->exists());
        });
    }

    public function test_the_deploy_gives_the_stored_nutritionist_role_its_new_permissions_and_links_the_accounts_there(): void
    {
        $club = $this->club();
        $role = $this->role($club, 'nutritionist');
        // The role as it was stored before (the owner took notes.view off): only the three new ones come.
        $this->asTenant($club, fn () => $role->forceFill(['permissions' => ['nutrition.view'], 'description' => 'المشتركات في باقات التغذية المسندة إليها فقط: الاسم والهاتف والباقة والتواريخ والحالة وجلسات المتابعة المتبقية، دون بيانات مالية.'])->save());
        $marwa = $this->marwaWithAClient($club);
        $user = $this->staff($club, 'nutritionist', ['name' => 'مروة']);
        $lone = $this->staff($club, 'nutritionist', ['name' => 'سلمى']);

        (require database_path('migrations/2026_12_15_000100_nutritionists_register_clients_and_see_theirs.php'))->up();
        $this->artisan('gym:link-staff-accounts')->assertSuccessful();

        $this->asTenant($club, function () use ($role, $marwa, $user, $lone) {
            $role = $role->fresh();
            $this->assertEqualsCanonicalizing(['nutrition.view', 'members.view', 'members.manage', 'members.documents'], $role->permissions);
            $this->assertStringContainsString('تسجيل مشتركة جديدة', $role->description);
            $this->assertSame($user->id, $marwa->fresh()->user_id);
            $this->assertFalse(Trainer::where('user_id', $lone->id)->exists(), 'nothing is added to the team by the deploy');
        });
        $this->actingAs($user->fresh())->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('subscriptions.data.0.member.name', 'نورة'));
        $this->actingAs($user->fresh())->get(route('club.members.create'))->assertOk();
    }

    public function test_a_record_made_for_her_account_that_was_given_clients_since_merges_into_her_own(): void
    {
        $club = $this->club();
        $marwa = $this->marwaWithAClient($club);
        $user = $this->staff($club, 'nutritionist', ['name' => 'مروة']);
        // An earlier save made her a record of her own (its audit row says so), and the fair share gave it a client.
        $made = $this->asTenant($club, function () use ($club, $user) {
            $made = Trainer::create(['name' => 'مروة', 'role' => 'nutritionist', 'is_active' => true, 'is_public' => false, 'user_id' => $user->id]);
            app(AuditLogger::class)->log('employee.panel_linked', $user, ['trainer' => $made->id, 'role' => 'nutritionist', 'created' => true]);
            app(PaidSales::class)->pt($this->member($club, ['full_name' => 'هدى']), PtPackage::where('name', 'التغذية العامة')->sole(), $made, ['method' => 'cash']);

            return $made;
        });

        $this->asTenant($club, fn () => app(StaffPanelLink::class)->syncAccount($user, create: false));

        $this->asTenant($club, function () use ($marwa, $made, $user) {
            $this->assertSame($user->id, $marwa->fresh()->user_id);
            $this->assertSame(2, PtSubscription::where('trainer_id', $marwa->id)->count(), 'her clients on one record');
            $this->assertSame([0, false], [PtSubscription::where('trainer_id', $made->id)->count(), (bool) $made->fresh()->is_active]);
        });
        $this->actingAs($user->fresh())->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 2));
    }
}
