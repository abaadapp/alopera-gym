<?php

namespace App\Console\Commands;

use App\Core\Auth\SystemRoleSync;
use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Brings each club's stored system roles in step with SystemRoles (App\Core\Auth\SystemRoleSync): reception and the
 * trainer get their new defaults and lose what they must never hold, the nutritionist role is created, the manager
 * gets the new view permissions. Custom roles and personal permission lists are not touched; every change is in the
 * audit trail. The migration 2026_12_02_000100 runs it once on deploy; running it again changes nothing.
 *
 *   php artisan gym:sync-roles [--tenant=slug]
 */
class SyncSystemRoles extends Command
{
    protected $signature = 'gym:sync-roles {--tenant= : one club by its slug}';

    protected $description = 'Update the stored system roles (reception, trainer, nutritionist, manager) to their current definitions';

    public function handle(SystemRoleSync $sync): int
    {
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->orderBy('id')->get();
        if ($tenants->isEmpty()) {
            $this->warn('No club to update.');

            return self::SUCCESS;
        }

        foreach ($tenants as $tenant) {
            $result = $sync->sync($tenant);
            $this->line("[{$tenant->slug}] ".collect($result)->map(fn ($state, $key) => "{$key}: {$state}")->implode(', '));
        }

        return self::SUCCESS;
    }
}
