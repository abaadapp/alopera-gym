<?php

namespace Tests\Feature;

use App\Core\Auth\PermissionRegistry;
use App\Core\Auth\SystemRoles;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** The shift permissions (2026-12-09): registered, held by the manager (new club or existing one), not by reception. */
class ShiftPermissionsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const NEW = ['staff_shifts.view', 'staff_shifts.manage'];

    public function test_both_permissions_are_registered(): void
    {
        foreach (self::NEW as $permission) {
            $this->assertContains($permission, PermissionRegistry::all());
        }
    }

    public function test_a_new_club_manager_has_them_and_reception_does_not(): void
    {
        $definitions = SystemRoles::definitions();
        foreach (self::NEW as $permission) {
            $this->assertContains($permission, $definitions[SystemRoles::MANAGER]['permissions']);
            $this->assertNotContains($permission, $definitions[SystemRoles::RECEPTION]['permissions']);
        }
    }

    public function test_the_migration_grants_them_to_an_existing_manager_role_only(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            $manager = Role::where('key', SystemRoles::MANAGER)->firstOrFail();
            $manager->forceFill(['permissions' => array_values(array_diff($manager->permissions, self::NEW))])->save();
        });

        $migration = require base_path('database/migrations/2026_12_09_000200_grant_staff_shifts_to_manager.php');
        $migration->up();

        $this->asTenant($club, function () {
            $manager = Role::where('key', SystemRoles::MANAGER)->firstOrFail();
            $reception = Role::where('key', SystemRoles::RECEPTION)->firstOrFail();
            foreach (self::NEW as $permission) {
                $this->assertContains($permission, $manager->permissions);
                $this->assertNotContains($permission, $reception->permissions);
            }
        });
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'roles.synced']);
    }

    public function test_the_migration_does_not_give_back_what_the_owner_took_from_the_manager(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            $manager = Role::where('key', SystemRoles::MANAGER)->firstOrFail();
            $manager->forceFill(['permissions' => array_values(array_diff($manager->permissions, [...self::NEW, 'nutrition.view_all']))])->save();
        });

        (require base_path('database/migrations/2026_12_09_000200_grant_staff_shifts_to_manager.php'))->up();

        $this->asTenant($club, function () {
            $permissions = Role::where('key', SystemRoles::MANAGER)->firstOrFail()->permissions;
            $this->assertContains('staff_shifts.view', $permissions);
            $this->assertNotContains('nutrition.view_all', $permissions);
        });
    }

    public function test_running_the_role_sync_again_changes_nothing(): void
    {
        $club = $this->club();
        Artisan::call('gym:sync-roles', ['--tenant' => $club->slug]);
        $before = $this->asTenant($club, fn () => Role::where('key', SystemRoles::MANAGER)->value('permissions'));

        Artisan::call('gym:sync-roles', ['--tenant' => $club->slug]);

        $this->assertSame($before, $this->asTenant($club, fn () => Role::where('key', SystemRoles::MANAGER)->value('permissions')));
    }
}
