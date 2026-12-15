<?php

namespace App\Console\Commands;

use App\Core\Auth\SystemRoles;
use App\Core\Tenancy\TenantContext;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Payroll\Services\StaffPanelLink;
use Illuminate\Console\Command;

/**
 * Links every active trainer's and nutritionist's account to her own record in the team (StaffPanelLink::syncAccount,
 * nothing created), once after the deploy of 2026-12-15: accounts given from the demo had none, and an account saved
 * before had an empty record of its own while her clients sat on the record the owner made in «المدربات». Running it
 * again changes nothing more.
 */
class LinkStaffAccounts extends Command
{
    protected $signature = 'gym:link-staff-accounts';

    protected $description = 'Link each trainer\'s and nutritionist\'s account to her own record in the team (creates nothing)';

    public function handle(TenantContext $tenants, StaffPanelLink $links): int
    {
        $count = 0;
        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($tenants, $links, &$count) {
            $tenants->run($tenant, function () use ($tenant, $links, &$count) {
                $roles = Role::whereIn('key', [SystemRoles::TRAINER, SystemRoles::NUTRITIONIST])->pluck('id');
                User::ofTenant($tenant->id)->with('role')->whereIn('role_id', $roles)->where('is_active', true)->orderBy('id')
                    ->each(function (User $user) use ($links, &$count) {
                        $links->syncAccount($user, create: false);
                        $count++;
                    });
            });
        });
        $this->info("Checked {$count} account(s).");

        return self::SUCCESS;
    }
}
