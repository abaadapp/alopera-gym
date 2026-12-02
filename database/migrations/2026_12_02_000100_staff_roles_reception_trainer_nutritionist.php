<?php

use App\Core\Auth\SystemRoles;
use App\Core\Auth\SystemRoleSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The staff roles the club asked for (December 2026), for a club that already exists (a new club gets them from
 * SystemRoles): reception's daily work without the financial figures, the trainer view-only, and the new nutritionist
 * role. SystemRoleSync::plan() says what each stored system role becomes (the same rule as `php artisan
 * gym:sync-roles`, which may be run again and then changes nothing); only system roles are touched — custom roles and
 * each person's own list stay as they are. Every change is written to the audit trail (role.updated / role.created with
 * before and after, and roles.synced with what was added and removed).
 *
 * The new permissions (plans.view, pt.view, pt.sessions, nutrition.view, nutrition.view_all) need no grant elsewhere:
 * whoever manages the plans or personal training (plans.manage, pt.manage) still opens the same pages (the gates
 * plans.records and pt.records), so no custom role or personal list loses anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('roles')->where('is_system', true)->whereIn('key', [SystemRoles::RECEPTION, SystemRoles::TRAINER, SystemRoles::MANAGER])
            ->orderBy('id')->each(function ($role) {
                $stored = array_values(array_filter(json_decode($role->permissions ?? '[]', true) ?: [], 'is_string'));
                if (in_array('*', $stored, true)) {
                    return;
                }
                $plan = SystemRoleSync::plan($role->key, $stored, $role->description);
                if ($plan['added'] === [] && $plan['removed'] === [] && $plan['description'] === $role->description) {
                    return;
                }
                DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($plan['permissions']), 'description' => $plan['description'], 'updated_at' => now()]);
                $this->audit($role->tenant_id, 'role.updated', $role->id, ['permissions' => $stored, 'description' => $role->description],
                    ['permissions' => $plan['permissions'], 'description' => $plan['description']]);
                $this->audit($role->tenant_id, 'roles.synced', $role->id, null, null, ['role' => $role->key, 'added' => $plan['added'], 'removed' => $plan['removed']]);
            });

        $nutritionist = SystemRoles::definitions()[SystemRoles::NUTRITIONIST];
        $have = DB::table('roles')->where('key', SystemRoles::NUTRITIONIST)->pluck('tenant_id')->all();
        DB::table('tenants')->whereNotIn('id', $have)->orderBy('id')->pluck('id')->each(function ($tenantId) use ($nutritionist) {
            $values = ['key' => SystemRoles::NUTRITIONIST, 'name' => $nutritionist['name'], 'description' => $nutritionist['description'], 'permissions' => $nutritionist['permissions'], 'is_system' => true, 'is_locked' => false];
            $id = DB::table('roles')->insertGetId(['tenant_id' => $tenantId, 'permissions' => json_encode($nutritionist['permissions'])] + $values + ['created_at' => now(), 'updated_at' => now()]);
            $this->audit($tenantId, 'role.created', $id, null, $values);
            $this->audit($tenantId, 'roles.synced', $id, null, null, ['role' => SystemRoles::NUTRITIONIST, 'added' => $nutritionist['permissions'], 'removed' => []]);
        });
    }

    public function down(): void
    {
        // The roles may already hold staff: nothing is taken back (as the earlier role migrations).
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
