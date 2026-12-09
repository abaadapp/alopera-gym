<?php

namespace App\Console\Commands;

use App\Core\Demo\DemoStaff;
use App\Core\Tenancy\HomeGym;
use Illuminate\Console\Command;

/**
 * The gym's staff in the demo club, each with her own account (DemoStaff), after `gym:demo`:
 *
 *   php artisan gym:demo-staff                     new staff get an account; everyone else keeps her password
 *   php artisan gym:demo-staff --reset-passwords   everyone gets a new password (someone forgot hers)
 *
 * Prints each one's name, role, sign-in email and password once: send each employee her own line.
 */
class CopyStaffToDemo extends Command
{
    protected $signature = 'gym:demo-staff {--reset-passwords : give every copied account a new password}';

    protected $description = 'Give each of the gym\'s staff her own account in the demo club, with her role';

    public function handle(DemoStaff $staff): int
    {
        $gym = HomeGym::tenant();
        $demo = HomeGym::demo();
        if (! $gym || ! $demo || $gym->is($demo) || ! $demo->setting('is_demo', false)) {
            $this->error('No demo club beside the gym: set GYM_HOME_CLUB and GYM_DEMO_CLUB, then build it with gym:demo first.');

            return self::FAILURE;
        }

        $rows = $staff->copy($gym, $demo, (bool) $this->option('reset-passwords'));
        $this->table(['الاسم', 'الدور', 'البريد للدخول', 'كلمة المرور'], array_map(fn (array $r) => [$r['name'], $r['role'], $r['email'], $r['password']], $rows));
        $this->info('الدخول من '.route('login').' — أرسلي لكل موظفة سطرها وحده. «'.DemoStaff::KEPT.'»: كلمة مرورها السابقة (--reset-passwords لكلمات جديدة).');

        return self::SUCCESS;
    }
}
