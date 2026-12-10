<?php

namespace App\Console\Commands;

use App\Core\Audit\AuditLogger;
use App\Core\Demo\DemoStaff;
use App\Core\Tenancy\HomeGym;
use App\Core\Tenancy\TenantContext;
use App\Models\Role;
use App\Models\User;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The staff's demo logins become their gym logins (owner's decision, 2026-12-10): each employee of the gym whose file
 * has no account yet, and who has an account in the demo (gym:demo-staff), gets an account in the gym with the same
 * email, role and password; her demo account moves to the demo's own domain (<name>@demo.aloperagym.om), same password.
 * Only sign-ins move: none of the demo's made-up data (members, invoices, …) reaches the gym.
 *
 *   php artisan gym:demo-logins-to-gym --dry-run   what would be done, nothing changed
 *   php artisan gym:demo-logins-to-gym
 *
 * The password is not known here: the demo account's hash is copied, so the password is the one the owner gave there.
 */
class DemoLoginsToGym extends Command
{
    protected $signature = 'gym:demo-logins-to-gym {--dry-run : show what would be done and change nothing}';

    protected $description = 'Give each of the gym\'s staff with no account a gym account with her demo email and password';

    public function handle(TenantContext $tenants, AuditLogger $audit): int
    {
        $gym = HomeGym::tenant();
        $demo = HomeGym::demo();
        if (! $gym || ! $demo || $gym->is($demo) || ! $demo->setting('is_demo', false)) {
            $this->error('No demo club beside the gym: set GYM_HOME_CLUB and GYM_DEMO_CLUB first.');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $links = DB::table('demo_mirror_links')->where('table_name', 'gym_employees')->orderBy('source_id')->pluck('target_id', 'source_id');

        $rows = [];
        foreach ($links as $gymFileId => $demoFileId) {
            $file = $tenants->run($gym, fn () => Employee::find($gymFileId));
            if (! $file || $file->status === 'terminated') {
                continue;
            }
            $demoAccount = $tenants->run($demo, fn () => ($f = Employee::find($demoFileId)) && $f->user_id ? User::with('role:id,key,name')->find($f->user_id) : null);
            if ($file->user_id) {
                $rows[] = [$file->name, '—', '—', 'لها حساب في النادي، لم يتغيّر'];

                continue;
            }
            if (! $demoAccount) {
                $rows[] = [$file->name, '—', '—', 'لا حساب لها في الديمو'];

                continue;
            }
            $email = $demoAccount->email;
            if (str_ends_with($email, '@'.DemoStaff::DOMAIN)) {
                $rows[] = [$file->name, $demoAccount->role?->name ?? '—', $email, 'بريدها في الديمو تجريبي: أعطيها بريدًا (gym:demo-staff --email) ثم أعيدي'];

                continue;
            }
            $roleId = $tenants->run($gym, fn () => Role::where('key', $demoAccount->role?->key)->value('id'));
            if (! $roleId) {
                $rows[] = [$file->name, $demoAccount->role?->name ?? '—', $email, 'دورها غير موجود في النادي'];

                continue;
            }
            if ($dry) {
                $rows[] = [$file->name, $demoAccount->role?->name, $email, 'سيُنشأ حسابها في النادي (تجربة، لم يتغيّر شيء)'];

                continue;
            }

            DB::transaction(function () use ($tenants, $gym, $file, $demoAccount, $email, $roleId, $audit) {
                $local = Str::before($email, '@');
                $moved = $local.'@'.DemoStaff::DOMAIN;
                if (User::where('email', $moved)->exists()) {
                    $moved = $local.'.'.$demoAccount->id.'@'.DemoStaff::DOMAIN;
                }
                $demoAccount->forceFill(['email' => $moved])->save();

                $tenants->run($gym, function () use ($gym, $file, $demoAccount, $email, $roleId, $audit) {
                    $account = new User(['name' => $file->name, 'email' => $email, 'phone' => $file->phone]);
                    $account->tenant_id = $gym->id;
                    $account->role_id = $roleId;
                    $account->branch_id = $file->branch_id;
                    $account->email_verified_at = now();
                    // The demo account's hash, as it is: the same password, never known here.
                    $account->setRawAttributes(['password' => $demoAccount->getAuthPassword()] + $account->getAttributes());
                    $account->save();
                    $file->forceFill(['user_id' => $account->id])->save();
                    // Her record in the training team (classes, clients) opens to her account.
                    if ($file->trainer_id && ($trainer = Trainer::find($file->trainer_id)) && $trainer->user_id === null) {
                        $trainer->forceFill(['user_id' => $account->id])->save();
                    }
                    $audit->log('user.created', $account, ['employee' => $file->name, 'role_id' => $roleId, 'from' => 'demo login']);
                });
            });
            $rows[] = [$file->name, $demoAccount->role?->name, $email, 'أُنشئ حسابها في النادي (كلمة مرور الديمو نفسها)'];
        }

        $this->table(['الاسم', 'الدور', 'البريد', 'النتيجة'], $rows);
        $dry
            ? $this->info('تجربة فقط: لم يتغيّر شيء. شغّليه بدون --dry-run للتنفيذ.')
            : $this->info('الدخول للنادي من '.route('login').' بالبريد نفسه وكلمة المرور نفسها. حسابها في الديمو صار <الاسم>@'.DemoStaff::DOMAIN.'.');

        return self::SUCCESS;
    }
}
