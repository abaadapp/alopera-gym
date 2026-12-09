<?php

use App\Core\Auth\SystemRoles;
use App\Core\Auth\SystemRoleSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The staff shifts (2026-12-09) bring two permissions, staff_shifts.view and staff_shifts.manage. A new club's manager
 * gets them from SystemRoles (everything but a list); a club that exists gets them here, on its stored system manager
 * role only (SystemRoleSync::plan, the same rule as `php artisan gym:sync-roles`). Reception, the trainer, custom roles
 * and personal lists are not touched. Each change is in the audit trail.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['staff_shifts.view', 'staff_shifts.manage'];

    public function up(): void
    {
        DB::table('roles')->where('is_system', true)->where('key', SystemRoles::MANAGER)->orderBy('id')->each(function ($role) {
            $stored = array_values(array_filter(json_decode($role->permissions ?? '[]', true) ?: [], 'is_string'));
            if (in_array('*', $stored, true)) {
                return;
            }
            // Only the two new ones: what the owner took off the manager earlier (nutrition, plans…) stays off.
            $added = array_values(array_intersect(SystemRoleSync::plan($role->key, $stored, $role->description)['added'], self::PERMISSIONS));
            if ($added === []) {
                return;
            }
            $permissions = [...$stored, ...$added];
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions), 'updated_at' => now()]);
            $this->audit($role->tenant_id, 'role.updated', $role->id, ['permissions' => $stored], ['permissions' => $permissions]);
            $this->audit($role->tenant_id, 'roles.synced', $role->id, null, null, ['role' => $role->key, 'added' => $added, 'removed' => []]);
        });
    }

    public function down(): void
    {
        DB::table('roles')->where('is_system', true)->where('key', SystemRoles::MANAGER)->orderBy('id')->each(function ($role) {
            $stored = array_values(array_filter(json_decode($role->permissions ?? '[]', true) ?: [], 'is_string'));
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values(array_diff($stored, self::PERMISSIONS)))]);
        });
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
