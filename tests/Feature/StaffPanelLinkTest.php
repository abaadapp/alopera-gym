<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Payroll\Models\Employee;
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
}
