<?php

namespace App\Console\Commands;

use App\Core\Auth\SystemRoles;
use App\Core\Tenancy\HomeGym;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The demo club owner's sign-in (owner's decision, 2026-12-10), changed without rebuilding the demo:
 *
 *   php artisan gym:demo-owner --email=demo@gmail.com --password=12345678
 *
 * The demo club only. Never an email another account signs in with (the gym's included); 8 characters or more. The
 * panel's own rule (10 characters, mixed case, digits, not leaked) stays for every real account.
 */
class DemoOwnerLogin extends Command
{
    protected $signature = 'gym:demo-owner {--email= : the demo owner\'s new sign-in email} {--password= : the new password (8 characters or more)}';

    protected $description = 'Change the demo club owner\'s sign-in email and password';

    public function handle(): int
    {
        $demo = HomeGym::demo();
        if (! $demo || ! $demo->setting('is_demo', false) || $demo->is(HomeGym::tenant())) {
            $this->error('No demo club: set GYM_DEMO_CLUB and build it with gym:demo first.');

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->option('email')));
        $password = (string) $this->option('password');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('البريد غير صحيح؛ لم يتغيّر شيء.');

            return self::FAILURE;
        }
        if (mb_strlen($password) < 8) {
            $this->error('كلمة المرور 8 أحرف على الأقل؛ لم يتغيّر شيء.');

            return self::FAILURE;
        }

        $owner = User::where('tenant_id', $demo->id)->whereHas('role', fn ($q) => $q->where('key', SystemRoles::OWNER))->orderBy('id')->first();
        if (! $owner) {
            $this->error('لا حساب مالك في نادي الديمو؛ أعيدي بناءه بـ gym:demo --fresh.');

            return self::FAILURE;
        }
        if (DB::table('users')->where('email', $email)->where('id', '!=', $owner->id)->exists()) {
            $this->error("«{$email}» يدخل به حساب آخر (قد يكون في النادي نفسه)؛ لم يتغيّر شيء.");

            return self::FAILURE;
        }

        $owner->forceFill(['email' => $email, 'password' => $password, 'remember_token' => Str::random(60)])->save();
        $this->info('حساب مالكة الديمو: '.$email.' — الدخول من '.route('login'));

        return self::SUCCESS;
    }
}
