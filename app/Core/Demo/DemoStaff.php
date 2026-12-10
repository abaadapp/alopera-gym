<?php

namespace App\Core\Demo;

use App\Core\Auth\SystemRoles;
use App\Core\Tenancy\TenantContext;
use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftPattern;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PtService;
use App\Modules\Gym\Services\Shifts\RosterService;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\JobTitle;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * The gym's staff in the demo club (owner's decision, 2026-12-09): each employee whose service has not ended, the
 * owner aside, gets her own file and account there, by her name and with her role, to try her own panel on made-up
 * data. Her role is her real account's; without one, it comes from her job title; a job with no panel (cleaning) gets
 * a file only. Nothing private is copied: no salary, phone, email, ID or bank — the demo's are made up. Read from the
 * gym only; written to the demo club only.
 *
 * A demo file remembers which gym file it came from (demo_mirror_links, table gym_employees), so running it again
 * adds who is new and keeps everyone's password, unless asked to give new ones. A rebuilt demo (--fresh) starts over.
 *
 * The owner may choose (2026-12-09) each one's sign-in email (her English name at gmail.com) and one password for all.
 * An email another account already signs in with — the gym's included — is never given; it stays as it was.
 */
final class DemoStaff
{
    public const DOMAIN = 'demo.aloperagym.om';

    public const KEPT = '(كما هي)';

    /** A job title's words → the role of a staff member with no account of her own (first match wins). */
    private const ROLE_BY_TITLE = [
        'استقبال' => SystemRoles::RECEPTION, 'كاشير' => SystemRoles::CASHIER, 'نقطة البيع' => SystemRoles::CASHIER,
        'محاسب' => SystemRoles::FINANCE, 'مالي' => SystemRoles::FINANCE, 'مدرب' => SystemRoles::TRAINER, 'كوتش' => SystemRoles::TRAINER,
        'تغذية' => SystemRoles::NUTRITIONIST, 'مدير' => SystemRoles::MANAGER, 'مشرف' => SystemRoles::MANAGER,
    ];

    /** Made-up monthly salaries by role, in the demo only. */
    private const SALARY = [SystemRoles::MANAGER => 850, SystemRoles::FINANCE => 600, SystemRoles::TRAINER => 500, SystemRoles::NUTRITIONIST => 520,
        SystemRoles::RECEPTION => 380, SystemRoles::CASHIER => 360];

    public function __construct(private readonly TenantContext $tenants) {}

    /** @var list<string> what was asked and not done: an email taken or wrong, a name not among the staff */
    public array $warnings = [];

    /**
     * @param  ?string  $password  one password for every copied account (the owner's choice for the demo)
     * @param  array<string, string>  $emails  employee name => her sign-in email
     * @return list<array{name: string, role: string, email: string, password: string}> one row per employee, in the
     *                                                                                  gym's order; the password is shown once, or KEPT
     */
    public function copy(Tenant $gym, Tenant $demo, bool $newPasswords = false, ?string $password = null, array $emails = []): array
    {
        $this->warnings = [];
        if ($gym->is($demo) || ! $demo->setting('is_demo', false)) {
            throw new \LogicException('The gym\'s staff are copied to a club marked as the demo only.');
        }

        $source = $this->tenants->run($gym, fn () => Employee::with(['jobTitle:id,name', 'user:id,email,role_id', 'user.role:id,key'])
            ->where('status', '!=', 'terminated')->orderBy('id')->get()
            ->reject(fn (Employee $e) => $e->user?->role?->key === SystemRoles::OWNER)
            ->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->name, 'title' => $e->jobTitle?->name, 'role' => $e->user?->role?->key, 'email' => $e->user?->email])
            ->values()->all());

        $emails = collect($emails)->mapWithKeys(fn ($email, $name) => [trim((string) $name) => strtolower(trim((string) $email))])->all();

        return $this->tenants->run($demo, fn () => DB::transaction(fn () => $this->write($source, $newPasswords, $password, $emails)));
    }

    /** @param  list<array{id: int, name: string, title: ?string, role: ?string, email: ?string}>  $source */
    private function write(array $source, bool $newPasswords, ?string $chosen, array $emails): array
    {
        JobTitle::ensureDefaults();
        $titles = JobTitle::pluck('id', 'name');
        $roles = Role::pluck('id', 'key');
        $labels = Role::pluck('name', 'key');
        $branch = Branch::orderBy('id')->first();
        $shifts = Shift::where('kind', Shift::WORK)->whereNull('archived_at')->when($branch, fn ($q) => $q->where('branch_id', $branch->id))->orderBy('sort')->get();
        $links = DB::table('demo_mirror_links')->where('table_name', 'gym_employees')->pluck('target_id', 'source_id');
        $today = RosterService::today();

        $rows = [];
        foreach ($source as $n => $person) {
            $role = $this->roleFor($person, $roles->keys()->all());
            $file = isset($links[$person['id']]) ? Employee::find($links[$person['id']]) : null;
            if (! $file) {
                $file = Employee::create(['name' => $person['name'], 'job_title_id' => $titles[$person['title']] ?? null, 'branch_id' => $branch?->id,
                    'basic_salary' => self::SALARY[$role] ?? 220, 'payment_method' => 'cash', 'hired_at' => $today->subMonths(6)->toDateString()]);
                DB::table('demo_mirror_links')->updateOrInsert(['table_name' => 'gym_employees', 'source_id' => $person['id']], ['target_id' => $file->id, 'created_at' => now(), 'updated_at' => now()]);
            }

            $email = '—';
            $password = '—';
            $wanted = $emails[$person['name']] ?? null;
            unset($emails[$person['name']]);
            if ($role === null && $wanted !== null) {
                $this->warnings[] = $person['name'].': ملف فقط بلا حساب، فلا بريد لها.';
            }
            if ($role !== null) {
                $account = $file->user_id ? User::find($file->user_id) : null;
                $wanted = $wanted !== null && $this->usable($wanted, $account?->id, $person['name']) ? $wanted : null;
                if (! $account) {
                    $password = $chosen ?? Str::password(12, symbols: false);
                    $account = new User(['name' => $person['name'], 'email' => $wanted ?? $this->emailFor($person), 'password' => $password]);
                    $account->tenant_id = $file->tenant_id;
                    $account->role_id = $roles[$role];
                    $account->email_verified_at = now();
                    if ($branch && Schema::hasColumn('users', 'branch_id')) {
                        $account->branch_id = $branch->id;
                    }
                    $account->save();
                    $file->forceFill(['user_id' => $account->id])->save();
                } else {
                    $password = $chosen ?? ($newPasswords ? Str::password(12, symbols: false) : self::KEPT);
                    $change = $password !== self::KEPT ? ['password' => $password, 'remember_token' => Str::random(60)] : [];
                    $wanted !== null && $wanted !== $account->email && $change += ['email' => $wanted];
                    $change !== [] && $account->forceFill($change)->save();
                }
                $email = $account->email;
                if ($role === SystemRoles::TRAINER || $role === SystemRoles::NUTRITIONIST) {
                    $record = $this->teamRecordFor($file, $account, $role === SystemRoles::NUTRITIONIST ? Trainer::NUTRITIONIST : Trainer::TRAINER);
                    $record->role === Trainer::NUTRITIONIST && $this->nutritionClients($record, $person['name']);
                }
            }

            if ($shifts->isNotEmpty() && ! ShiftPattern::where('employee_id', $file->id)->exists()) {
                DemoClubBuilder::rosterLines($file, $shifts[$n % $shifts->count()], $today, $n, null);
            }
            $rows[] = ['name' => $person['name'], 'role' => $role ? (string) ($labels[$role] ?? $role) : 'ملف فقط', 'email' => $email, 'password' => $password];
        }

        foreach (array_keys($emails) as $name) {
            $this->warnings[] = $name.': ليست بين موظفات النادي (اكتبي الاسم كما في الجدول).';
        }
        $roster = app(RosterService::class);
        $roster->generate($today, $roster->horizonEnd($today));

        return $rows;
    }

    /** @param  list<string>  $known  the demo club's role keys */
    private function roleFor(array $person, array $known): ?string
    {
        if ($person['role'] !== null && $person['role'] !== SystemRoles::OWNER && in_array($person['role'], $known, true)) {
            return $person['role'];
        }
        foreach (self::ROLE_BY_TITLE as $words => $role) {
            if ($person['title'] !== null && str_contains($person['title'], $words) && in_array($role, $known, true)) {
                return $role;
            }
        }

        // An account of her own whose role the demo does not have: still her own panel, as reception.
        return $person['role'] !== null ? SystemRoles::RECEPTION : null;
    }

    /** The part of her real email before @ on the demo's own domain, else staff<file id>; never an address already used. */
    private function emailFor(array $person): string
    {
        $local = strtolower(preg_replace('/[^A-Za-z0-9._-]/', '', Str::before((string) $person['email'], '@')) ?? '');
        $local = trim($local, '._-') !== '' ? trim($local, '._-') : 'staff'.$person['id'];
        $email = $local.'@'.self::DOMAIN;

        return User::where('email', $email)->exists() ? $local.'.'.$person['id'].'@'.self::DOMAIN : $email;
    }

    /** An email no other account signs in with (the gym's included), else a warning and null. */
    private function usable(string $email, ?int $self, string $name): bool
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->warnings[] = $name.': «'.$email.'» ليس بريدًا صحيحًا، بقي بريدها كما هو.';

            return false;
        }
        if (DB::table('users')->where('email', $email)->when($self, fn ($q, $id) => $q->where('id', '!=', $id))->exists()) {
            $this->warnings[] = $name.': «'.$email.'» يدخل به حساب آخر (قد يكون في النادي نفسه)، بقي بريدها كما هو.';

            return false;
        }

        return true;
    }

    /**
     * Her record in the training team, which her pages read (her classes, her clients): a trainer takes over a made-up
     * coach no account has, else gets one of her own; a nutritionist gets a nutritionist's record of her own.
     */
    private function teamRecordFor(Employee $file, User $account, string $role): Trainer
    {
        $record = Trainer::where('user_id', $account->id)->first()
            ?? ($role === Trainer::TRAINER ? Trainer::whereNull('user_id')->where('role', Trainer::TRAINER)
                ->whereNotIn('id', Employee::whereNotNull('trainer_id')->select('trainer_id'))->orderBy('sort')->first() : null)
            ?? new Trainer(['sort' => (int) Trainer::max('sort') + 1]);
        $record->fill(['name' => $file->name, 'user_id' => $account->id, 'role' => $role])->save();
        $file->forceFill(['trainer_id' => $record->id])->save();

        return $record;
    }

    /**
     * A nutritionist with no clients yet gets three, each with a nutrition package paid in full (the demo records
     * nothing unpaid). The gym's nutrition package is used when the demo has one, else a made-up one.
     */
    private function nutritionClients(Trainer $record, string $name): void
    {
        if (PtSubscription::where('trainer_id', $record->id)->exists()) {
            return;
        }
        $package = PtPackage::where('service', 'nutrition')->where('is_active', true)->orderBy('id')->first()
            ?? PtPackage::create(['name' => 'متابعة غذائية شهرية', 'service' => 'nutrition', 'sessions_count' => 4, 'session_minutes' => 30, 'price' => 25, 'validity_days' => 30]);
        // Members with an active membership and no nutrition package yet; each nutritionist starts at her own place.
        $free = Member::whereHas('memberships', fn ($q) => $q->where('status', Membership::ACTIVE))
            ->whereDoesntHave('ptSubscriptions', fn ($q) => $q->whereHas('package', fn ($p) => $p->where('service', 'nutrition')))->orderBy('id')->pluck('id');
        $start = $free->isEmpty() ? 0 : ($record->id * 3) % $free->count();
        $members = Member::whereIn('id', $free->slice($start)->concat($free->take($start))->take(3)->all())->get();

        $owner = User::where('tenant_id', $record->tenant_id)->whereHas('role', fn ($q) => $q->where('key', SystemRoles::OWNER))->orderBy('id')->first();
        $previous = Auth::guard('web')->user();
        $owner && Auth::guard('web')->setUser($owner);
        try {
            foreach ($members as $member) {
                DB::transaction(function () use ($member, $package, $record) {
                    $sub = app(PtService::class)->sell($member, $package, $record);
                    app(PaymentService::class)->record($sub->invoice()->firstOrFail(), $sub->price, 'cash');
                });
            }
        } catch (Throwable $e) {
            $this->warnings[] = $name.': لم تُضف لها مشتركات تغذية ('.$e->getMessage().').';
        } finally {
            $previous ? Auth::guard('web')->setUser($previous) : Auth::guard('web')->forgetUser();
        }
    }
}
