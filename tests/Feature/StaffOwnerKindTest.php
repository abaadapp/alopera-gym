<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Owners and users in the staff section: added as «مالك» (the owner's role, by an owner only) or «مستخدم» (a role
 * chosen), a salary optional — payroll skips who has no pay. Their face and finger on the gate are #268's.
 */
class StaffOwnerKindTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function role(Tenant $club, string $key): int
    {
        return (int) $this->asTenant($club, fn () => Role::where('key', $key)->value('id'));
    }

    private function add(Tenant $club, User $by, array $fields): Employee
    {
        $this->actingAs($by)->post(route('club.employees.store'), $fields + ['status' => 'active', 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        return $this->asTenant($club, fn () => Employee::where('name', $fields['name'])->firstOrFail());
    }

    public function test_an_owner_and_a_user_are_added_without_a_salary(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $partner = $this->add($club, $owner, ['name' => 'شريك', 'account_mode' => 'new', 'account_email' => 'partner@club.test', 'account_role_id' => $this->role($club, 'owner')]);
        $desk = $this->add($club, $owner, ['name' => 'هند', 'basic_salary' => '', 'account_mode' => 'new', 'account_email' => 'hind@club.test', 'account_role_id' => $this->role($club, 'reception')]);

        $this->assertSame('0.000', $partner->basic_salary);
        $this->assertSame('0.000', $desk->basic_salary);
        $this->assertTrue(User::findOrFail($partner->user_id)->isOwner());
        $this->assertSame($this->role($club, 'reception'), User::findOrFail($desk->user_id)->role_id);
    }

    public function test_only_an_owner_adds_an_owner(): void
    {
        $club = $this->club();
        $manager = $this->staff($club, 'manager');

        $this->actingAs($manager)->post(route('club.employees.store'), [
            'name' => 'دخيل', 'status' => 'active', 'payment_method' => 'cash',
            'account_mode' => 'new', 'account_email' => 'x@club.test', 'account_role_id' => $this->role($club, 'owner'),
        ]);

        $this->assertNull(User::where('email', 'x@club.test')->first());
    }
}
