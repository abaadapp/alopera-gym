<?php

namespace App\Console\Commands;

use App\Core\Auth\SystemRoles;
use App\Core\Tenancy\HomeGym;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Gym\Setup\ClientCatalogue;
use App\Modules\Gym\Setup\ClientSetup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts the club's real catalogue in (ClientCatalogue): staff, plans, opening offers, training and nutrition packages,
 * the weekly timetable, and the website's words and hours as a draft. A dry run by default: everything is done inside
 * a transaction, printed, then rolled back. --apply keeps it.
 *
 *   php artisan gym:client-setup            # show what would change
 *   php artisan gym:client-setup --apply    # do it (the site's words stay a draft)
 *   php artisan gym:client-setup --apply --publish-site
 */
class ClientSetupCommand extends Command
{
    protected $signature = 'gym:client-setup {--apply : keep the changes (otherwise a dry run)} {--publish-site : publish the website draft too}';

    protected $description = 'Put the club\'s staff, plans, packages, timetable and opening hours in (dry run unless --apply)';

    public function handle(TenantContext $tenants, ClientSetup $setup): int
    {
        $gym = HomeGym::tenant();
        if (! $gym) {
            $this->error('No single gym found on this installation (set gym.home_club).');

            return self::FAILURE;
        }

        return $tenants->run($gym, function () use ($gym, $setup) {
            $owner = User::ofTenant($gym->id)->whereHas('role', fn ($q) => $q->where('key', SystemRoles::OWNER))->orderBy('id')->first();
            if (! $owner) {
                $this->error('The gym has no owner account to save the website draft as.');

                return self::FAILURE;
            }

            $apply = (bool) $this->option('apply');
            DB::beginTransaction();
            try {
                $log = $setup->run($owner, (bool) $this->option('publish-site'));
                $apply ? DB::commit() : DB::rollBack();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            $this->table(['القسم', 'الإجراء', 'العنصر'], array_map(fn ($l) => [$l['area'], $l['action'], $l['item']], $log));
            $changed = count(array_filter($log, fn ($l) => $l['action'] !== 'unchanged'));
            $this->newLine();
            $this->line('نقاط تحتاج تأكيد العميلة:');
            foreach (ClientCatalogue::PENDING as $point) {
                $this->line(' - '.$point);
            }
            $this->newLine();
            $apply
                ? $this->info("Applied: $changed change(s).")
                : $this->warn("Dry run: $changed change(s) would be made. Nothing was saved. Run again with --apply.");

            return self::SUCCESS;
        });
    }
}
