<?php

use App\Core\Auth\SystemRoles;
use App\Core\Auth\SystemRoleSync;
use App\Core\Tenancy\TenantContext;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Payroll\Services\StaffPanelLink;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The nutritionists (owner's request, 2026-12-15), for a club that already exists (a new club gets it from SystemRoles):
 *
 * 1. Her stored system role gets what its definition now holds: members.view, members.manage (she registers a new
 *    client) and members.documents (her files in the member's documents) — only these, so what the owner took off the
 *    role earlier stays off (SystemRoleSync::plan, the rule of `php artisan gym:sync-roles`); its description, while
 *    still the old default, becomes the new one. Custom roles and personal lists are not touched; each change is in
 *    the audit trail.
 * 2. Every trainer's and nutritionist's account already there is linked to her own record in the team
 *    (StaffPanelLink::syncAccount, with nothing created): the accounts given from the demo had none, and an account
 *    saved before had an empty record of its own while her clients sat on the record the owner made in «المدربات».
 */
return new class extends Migration
{
    private const PERMISSIONS = ['members.view', 'members.manage', 'members.documents'];

    public function up(): void
    {
        DB::table('roles')->where('is_system', true)->where('key', SystemRoles::NUTRITIONIST)->orderBy('id')->each(function ($role) {
            $stored = array_values(array_filter(json_decode($role->permissions ?? '[]', true) ?: [], 'is_string'));
            if (in_array('*', $stored, true)) {
                return;
            }
            $plan = SystemRoleSync::plan($role->key, $stored, $role->description);
            $added = array_values(array_intersect($plan['added'], self::PERMISSIONS));
            if ($added === [] && $plan['description'] === $role->description) {
                return;
            }
            $permissions = [...$stored, ...$added];
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions), 'description' => $plan['description'], 'updated_at' => now()]);
            $this->audit($role->tenant_id, 'role.updated', $role->id, ['permissions' => $stored, 'description' => $role->description], ['permissions' => $permissions, 'description' => $plan['description']]);
            $this->audit($role->tenant_id, 'roles.synced', $role->id, null, null, ['role' => $role->key, 'added' => $added, 'removed' => []]);
        });

        $tenants = app(TenantContext::class);
        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($tenants) {
            $tenants->run($tenant, function () use ($tenant) {
                $roles = Role::whereIn('key', [SystemRoles::TRAINER, SystemRoles::NUTRITIONIST])->pluck('id');
                User::ofTenant($tenant->id)->with('role')->whereIn('role_id', $roles)->where('is_active', true)->orderBy('id')
                    ->each(fn (User $user) => app(StaffPanelLink::class)->syncAccount($user, create: false));
            });
        });
    }

    public function down(): void
    {
        // Accounts may already use them: nothing is taken back (as the earlier role migrations).
    }

    /** One audit row, as AuditLogger writes it (the actor is the system: a deploy). */
    private function audit(int $tenantId, string $event, int $roleId, ?array $old, ?array $new, array $properties = []): void
    {
        DB::table('audit_logs')->insert([
            'tenant_id' => $tenantId, 'actor_type' => 'system', 'actor_id' => null, 'actor_name' => null, 'event' => $event,
            'subject_type' => 'Role', 'subject_id' => $roleId,
            'old_values' => $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
            'new_values' => $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null,
            'properties' => $properties ? json_encode($properties, JSON_UNESCAPED_UNICODE) : null,
            'ip_address' => null, 'user_agent' => null, 'created_at' => now(),
        ]);
    }
};
