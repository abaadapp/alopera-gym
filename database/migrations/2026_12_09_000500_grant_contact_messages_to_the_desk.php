<?php

use App\Core\Auth\SystemRoles;
use App\Core\Auth\SystemRoleSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The website's contact messages reach the desk (owner's decision, 2026-12-09): a new permission, website.messages,
 * that reception and the manager hold by their definitions (SystemRoles). A club that exists gets it here, on its
 * stored system reception and manager roles only (SystemRoleSync::plan, the same rule as `php artisan gym:sync-roles`),
 * and nothing else from those definitions. Custom roles and personal lists are not touched; a role that holds
 * website.manage keeps the messages through it. Each change is in the audit trail.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['website.messages'];

    private const ROLES = [SystemRoles::RECEPTION, SystemRoles::MANAGER];

    public function up(): void
    {
        DB::table('roles')->where('is_system', true)->whereIn('key', self::ROLES)->orderBy('id')->each(function ($role) {
            $stored = array_values(array_filter(json_decode($role->permissions ?? '[]', true) ?: [], 'is_string'));
            if (in_array('*', $stored, true)) {
                return;
            }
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
        DB::table('roles')->where('is_system', true)->whereIn('key', self::ROLES)->orderBy('id')->each(function ($role) {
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
