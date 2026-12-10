<?php

use App\Core\Auth\SystemRoles;
use App\Core\Auth\SystemRoleSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The owner's decision (2026-12-09): whoever holds the drawer opens and closes her own cash shift and sees its summary —
 * a new permission, cash_shifts.own, narrower than cash_shifts.manage (no other shift, no moving cash to the bank). A
 * new club's reception, cashier and manager get it from SystemRoles; a club that exists gets it here, on its stored
 * system reception, cashier and manager roles only (SystemRoleSync::plan, the same rule as `php artisan gym:sync-roles`).
 * The manager needs it too: a manager gives staff only roles whose permissions she holds herself, so without it she
 * could no longer add a reception or cashier account. Finance, the trainer, custom roles and personal lists are not
 * touched. Each change is in the audit trail.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['cash_shifts.own'];

    private const ROLES = [SystemRoles::RECEPTION, SystemRoles::CASHIER, SystemRoles::MANAGER];

    public function up(): void
    {
        DB::table('roles')->where('is_system', true)->whereIn('key', self::ROLES)->orderBy('id')->each(function ($role) {
            $stored = array_values(array_filter(json_decode($role->permissions ?? '[]', true) ?: [], 'is_string'));
            if (in_array('*', $stored, true)) {
                return;
            }
            // Only the new one: what the owner took off these roles earlier stays off.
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
