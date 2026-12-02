<?php

use App\Core\Auth\SystemRoleSync;
use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;

/**
 * The staff roles the club asked for (December 2026), for a club that already exists (a new club gets them from
 * SystemRoles): reception's daily work without the financial figures, the trainer view-only, and the new nutritionist
 * role. SystemRoleSync says exactly what changes; only system roles are touched, every change is audited, and running
 * it again (php artisan gym:sync-roles) changes nothing.
 *
 * The new permissions (plans.view, pt.view, pt.sessions, nutrition.view, nutrition.view_all) need no grant elsewhere:
 * whoever manages the plans or personal training (plans.manage, pt.manage) still opens the same pages (the gates
 * plans.records and pt.records), so no custom role or personal list loses anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            app(SystemRoleSync::class)->sync($tenant);
        }
    }

    public function down(): void
    {
        // The roles may already hold staff: nothing is taken back (as the earlier role migrations).
    }
};
