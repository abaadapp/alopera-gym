<?php

namespace Tests\Feature;

use App\Core\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftPattern;
use App\Modules\Gym\Models\ShiftRequest;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\JobTitle;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The gym's staff in the demo club (owner's decision, 2026-12-09): each employee gets her own account there, by her
 * name and with her role, to try her own panel on made-up data and find what is wrong or missing. Nothing private is
 * copied (no salary, phone, ID or bank), and the gym's rows are never touched. The demo also shows shifts, the roster,
 * requests and attendance by employee file.
 */
class DemoStaffTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** @return array{0: Tenant, 1: array<string, Employee>} */
    private function gymWithStaff(): array
    {
        $gym = $this->club('Alopera');
        config(['gym.home_club' => $gym->slug, 'gym.demo_club' => 'demo']);
        $hind = $this->staff($gym, 'reception', ['name' => 'هند', 'email' => 'hind.r@aloperagym.om']);
        $reem = $this->staff($gym, 'trainer', ['name' => 'ريم', 'email' => 'reem@gmail.com']);
        $files = $this->asTenant($gym, function () use ($gym, $hind, $reem) {
            JobTitle::ensureDefaults();
            $title = fn (string $name) => JobTitle::where('name', $name)->value('id');
            $file = fn (string $name, ?User $account, string $job, string $status = 'active') => Employee::create([
                'name' => $name, 'user_id' => $account?->id, 'job_title_id' => $title($job), 'basic_salary' => '777.000', 'status' => $status,
                'payment_method' => 'bank', 'bank_name' => 'بنك حقيقي', 'iban' => 'OM810180000001299123456', 'phone' => '96899112233', 'email' => 'private@gmail.com',
            ]);

            return [
                'هند' => $file('هند', $hind, 'موظف استقبال'),
                'ريم' => $file('ريم', $reem, 'مدرب'),
                'سعاد' => $file('سعاد', null, 'موظف استقبال'),
                'صفية' => $file('صفية', null, 'عامل نظافة'),
                'منى' => $file('منى', null, 'موظف استقبال', 'terminated'),
                'المالكة' => $file('المالكة', $this->owner($gym), 'مدير النادي'),
            ];
        });

        return [$gym, $files];
    }

    private function buildDemo(): Tenant
    {
        $code = Artisan::call('gym:demo', ['--email' => 'demo@demo-owner.om', '--password' => '12345678', '--members' => 20]);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('SKIPPED', $output);
        $this->assertMatchesRegularExpression('/shifts and roster\s+\| 4 shifts, \d+ roster lines, \d+ days, 2 requests/', $output);

        return Tenant::where('slug', 'demo')->sole();
    }

    /** @return array<string, array{name: string, role: string, password: string}> by email, from the command's table */
    private function printed(string $output): array
    {
        $rows = [];
        foreach (explode("\n", $output) as $line) {
            $cells = array_map('trim', explode('|', $line));
            if (count($cells) >= 6 && str_contains($cells[3], '@')) {
                $rows[$cells[3]] = ['name' => $cells[1], 'role' => $cells[2], 'password' => $cells[4]];
            }
        }

        return $rows;
    }

    public function test_each_employee_gets_her_own_account_in_the_demo_and_signs_in_to_her_panel(): void
    {
        [$gym, $files] = $this->gymWithStaff();
        $gymUsers = User::where('tenant_id', $gym->id)->count();
        $demo = $this->buildDemo();

        $code = Artisan::call('gym:demo-staff');
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $printed = $this->printed($output);

        $this->assertSame(['hind.r@demo.aloperagym.om', 'reem@demo.aloperagym.om', 'staff'.$files['سعاد']->id.'@demo.aloperagym.om'], array_keys($printed));
        $this->assertSame('هند', $printed['hind.r@demo.aloperagym.om']['name']);

        $this->asTenant($demo, function () use ($printed) {
            $roleOf = fn (string $email) => User::where('email', $email)->sole()->role->key;
            $this->assertSame('reception', $roleOf('hind.r@demo.aloperagym.om'));
            $this->assertSame('trainer', $roleOf('reem@demo.aloperagym.om'));
            $this->assertSame('reception', $roleOf(array_keys($printed)[2]));

            // Her file in the demo, linked to her account, with nothing private of the real one.
            $hind = Employee::where('name', 'هند')->sole();
            $this->assertSame(User::where('email', 'hind.r@demo.aloperagym.om')->value('id'), $hind->user_id);
            $this->assertNotSame('777.000', (string) $hind->basic_salary);
            $this->assertNull($hind->iban);
            $this->assertNull($hind->email);
            $this->assertNotSame('96899112233', $hind->phone);
            $this->assertSame('موظف استقبال', $hind->jobTitle?->name);

            // A job with no panel: a file only. An ended service and the owner: not copied.
            $this->assertNull(Employee::where('name', 'صفية')->sole()->user_id);
            $this->assertSame(0, Employee::whereIn('name', ['منى', 'المالكة'])->count());

            // The trainer has classes to look at: she takes over one of the made-up trainers.
            $this->assertSame('ريم', Trainer::where('user_id', User::where('email', 'reem@demo.aloperagym.om')->value('id'))->sole()->name);

            // Everyone copied is on the weekly roster, with days ahead.
            foreach (['هند', 'سعاد', 'صفية'] as $name) {
                $file = Employee::where('name', $name)->sole();
                $this->assertTrue(ShiftPattern::where('employee_id', $file->id)->exists(), $name);
                $this->assertTrue(ShiftDay::where('employee_id', $file->id)->whereDate('date', '>', today())->exists(), $name);
            }
        });

        // The gym itself is untouched.
        $this->assertSame($gymUsers, User::where('tenant_id', $gym->id)->count());

        // She signs in with the password printed for her and sees the demo club's panel.
        $this->post(route('login'), ['email' => 'hind.r@demo.aloperagym.om', 'password' => $printed['hind.r@demo.aloperagym.om']['password']])->assertRedirect();
        $this->assertAuthenticatedAs(User::where('email', 'hind.r@demo.aloperagym.om')->sole());
        $this->followingRedirects()->get(route('club.dashboard'))->assertOk();
    }

    public function test_running_it_again_keeps_the_passwords_unless_asked_to_reset_them(): void
    {
        $this->gymWithStaff();
        $this->buildDemo();
        Artisan::call('gym:demo-staff');
        $first = $this->printed(Artisan::output())['hind.r@demo.aloperagym.om']['password'];

        $this->assertSame(0, Artisan::call('gym:demo-staff'));
        $this->assertSame('(كما هي)', $this->printed(Artisan::output())['hind.r@demo.aloperagym.om']['password']);
        $this->assertTrue(Hash::check($first, User::where('email', 'hind.r@demo.aloperagym.om')->sole()->password));
        $this->assertSame(1, User::where('email', 'hind.r@demo.aloperagym.om')->count());

        $this->assertSame(0, Artisan::call('gym:demo-staff', ['--reset-passwords' => true]));
        $second = $this->printed(Artisan::output())['hind.r@demo.aloperagym.om']['password'];
        $this->assertNotSame($first, $second);
        $this->assertTrue(Hash::check($second, User::where('email', 'hind.r@demo.aloperagym.om')->sole()->password));
    }

    /** The gym's own class of three (copied into the demo) still gets its upcoming bookings (seen on the live server, 2026-12-09). */
    public function test_a_gym_class_smaller_than_four_still_gets_upcoming_bookings(): void
    {
        [$gym] = $this->gymWithStaff();
        $this->asTenant($gym, fn () => Program::create(['name' => 'تدريب خاص', 'slug' => 'private-small', 'category' => 'class', 'default_capacity' => 3, 'duration_minutes' => 45, 'is_active' => true]));

        $this->buildDemo();
    }

    /** The owner's choice for the demo (2026-12-09): her English name at gmail.com, one easy password for everyone. */
    public function test_the_owner_sets_each_ones_email_and_one_password_for_all(): void
    {
        [$gym, $files] = $this->gymWithStaff();
        $demo = $this->buildDemo();
        Artisan::call('gym:demo-staff');

        $code = Artisan::call('gym:demo-staff', ['--password' => '12345678', '--email' => ['هند=Hind@Gmail.com', 'سعاد=suad@gmail.com', 'ريم=reem@gmail.com', 'أحد آخر=x@gmail.com']]);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $printed = $this->printed($output);

        $this->assertSame('12345678', $printed['hind@gmail.com']['password']);
        $this->assertSame('12345678', $printed['suad@gmail.com']['password']);
        // The gym's own ريم already signs in with reem@gmail.com: never given to a demo account.
        $this->assertArrayHasKey('reem@demo.aloperagym.om', $printed);
        $this->assertStringContainsString('reem@gmail.com', $output);
        $this->assertStringContainsString('أحد آخر', $output);
        $this->assertSame($gym->id, User::where('email', 'reem@gmail.com')->sole()->tenant_id);
        $this->asTenant($demo, fn () => $this->assertTrue(Hash::check('12345678', User::where('email', 'reem@demo.aloperagym.om')->sole()->password)));

        $this->post(route('login'), ['email' => 'hind@gmail.com', 'password' => '12345678'])->assertRedirect();
        $this->assertAuthenticatedAs(User::where('email', 'hind@gmail.com')->sole());
        $this->assertSame($demo->id, auth()->user()->tenant_id);

        // A password shorter than 8 is refused, and nothing changes.
        $this->assertSame(1, Artisan::call('gym:demo-staff', ['--password' => '1234']));
        $this->assertTrue(Hash::check('12345678', User::where('email', 'hind@gmail.com')->sole()->password));
    }

    /** «نسيت كلمة المرور» never mails a demo account: its address may be someone else's real inbox. */
    public function test_forgot_password_sends_nothing_for_a_demo_account(): void
    {
        $this->gymWithStaff();
        $this->buildDemo();
        Artisan::call('gym:demo-staff', ['--email' => ['هند=hind@gmail.com']]);
        Notification::fake();

        $this->post(route('password.email'), ['email' => 'hind@gmail.com'])->assertSessionHas('success');
        Notification::assertNothingSent();

        // The gym's own accounts still get their link.
        $this->post(route('password.email'), ['email' => 'hind.r@aloperagym.om'])->assertSessionHas('success');
        Notification::assertSentTo(User::where('email', 'hind.r@aloperagym.om')->sole(), ResetPassword::class);
    }

    /** A nutritionist sees her page linked, with clients of her own (seen on the live demo, 2026-12-09). */
    public function test_a_nutritionist_is_linked_to_her_nutritionist_record_with_clients(): void
    {
        [$gym] = $this->gymWithStaff();
        $marwa = $this->staff($gym, 'nutritionist', ['name' => 'مروة', 'email' => 'marwa.n@aloperagym.om']);
        $this->asTenant($gym, function () use ($marwa) {
            Employee::create(['name' => 'مروة', 'user_id' => $marwa->id, 'basic_salary' => '500.000', 'payment_method' => 'cash']);
            PtPackage::create(['name' => 'متابعة شهرية', 'service' => 'nutrition', 'sessions_count' => 4, 'price' => 30, 'validity_days' => 30]);
        });
        $demo = $this->buildDemo();

        Artisan::call('gym:demo-staff', ['--password' => '12345678', '--email' => ['مروة=marwa@gmail.com']]);

        $account = User::where('email', 'marwa@gmail.com')->sole();
        $this->asTenant($demo, function () use ($account) {
            $record = Trainer::where('user_id', $account->id)->sole();
            $this->assertSame(Trainer::NUTRITIONIST, $record->role);
            $this->assertSame('مروة', $record->name);
            $this->assertGreaterThan(0, PtSubscription::where('trainer_id', $record->id)->count());
            $this->assertSame(0, Invoice::whereIn('status', [...Invoice::OPEN_STATUSES, Invoice::DRAFT])->count());
        });

        // She sees her three clients on her page, as she opens it (active, the default tab).
        $this->actingAs($account)->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('linked', true)->where('subscriptions.total', 3)->etc());

        // Run again: still one record, no more clients made up.
        $count = $this->asTenant($demo, fn () => PtSubscription::count());
        Artisan::call('gym:demo-staff');
        $this->asTenant($demo, fn () => $this->assertSame([1, $count], [Trainer::where('user_id', $account->id)->count(), PtSubscription::count()]));
    }

    /** The owner's choice (2026-12-10): the demo's own owner signs in as demo@gmail.com with 12345678, without a rebuild. */
    public function test_the_demo_owners_sign_in_changes_without_a_rebuild(): void
    {
        [$gym] = $this->gymWithStaff();
        $demo = $this->buildDemo();
        $members = $this->asTenant($demo, fn () => Member::count());

        $code = Artisan::call('gym:demo-owner', ['--email' => 'Demo@Gmail.com', '--password' => '12345678']);
        $this->assertSame(0, $code, Artisan::output());

        $owner = User::where('email', 'demo@gmail.com')->sole();
        $this->assertSame($demo->id, $owner->tenant_id);
        $this->assertSame('owner', $owner->role->key);
        $this->assertTrue(Hash::check('12345678', $owner->password));
        $this->assertSame(0, User::where('email', 'demo@demo-owner.om')->count());
        $this->assertSame($members, $this->asTenant($demo, fn () => Member::count()));

        $this->post(route('login'), ['email' => 'demo@gmail.com', 'password' => '12345678'])->assertRedirect();
        $this->assertAuthenticatedAs($owner);
        $this->post(route('logout'));

        // Never an email another account signs in with (the gym's included), never a short password, nothing changed.
        $gymOwner = $this->owner($gym)->email;
        $this->assertSame(1, Artisan::call('gym:demo-owner', ['--email' => $gymOwner, '--password' => '12345678']));
        $this->assertSame(1, Artisan::call('gym:demo-owner', ['--email' => 'demo@gmail.com', '--password' => '1234']));
        $this->assertSame($gym->id, User::where('email', $gymOwner)->sole()->tenant_id);
        $this->assertTrue(Hash::check('12345678', $owner->fresh()->password));
    }

    /**
     * The owner's decision (2026-12-10): the staff tried the demo; each one with no account in the gym now gets one there
     * with the same email and password she has in the demo, and the demo account moves to the demo's own domain.
     */
    public function test_the_demo_logins_move_to_the_gym_for_staff_with_no_account_there(): void
    {
        [$gym, $files] = $this->gymWithStaff();
        $demo = $this->buildDemo();
        Artisan::call('gym:demo-staff', ['--password' => '12345678', '--email' => ['سعاد=suad@gmail.com']]);
        $hind = User::where('tenant_id', $gym->id)->where('email', 'hind.r@aloperagym.om')->sole();
        $gymUsers = User::where('tenant_id', $gym->id)->count();

        // A dry run shows what would be done and changes nothing.
        $this->assertSame(0, Artisan::call('gym:demo-logins-to-gym', ['--dry-run' => true]));
        $this->assertStringContainsString('suad@gmail.com', Artisan::output());
        $this->assertSame($gymUsers, User::where('tenant_id', $gym->id)->count());

        $code = Artisan::call('gym:demo-logins-to-gym');
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);

        // سعاد: a gym account with her demo email, role and password, linked to her gym file.
        $suad = User::where('email', 'suad@gmail.com')->sole();
        $this->assertSame($gym->id, $suad->tenant_id);
        $this->assertSame('reception', $this->asTenant($gym, fn () => $suad->role->key));
        $this->assertTrue(Hash::check('12345678', $suad->password));
        $this->assertSame($suad->id, $this->asTenant($gym, fn () => Employee::findOrFail($files['سعاد']->id)->user_id));
        // Her demo account keeps its password on the demo's domain.
        $demoSuad = User::where('tenant_id', $demo->id)->where('name', 'سعاد')->sole();
        $this->assertSame('suad@demo.aloperagym.om', $demoSuad->email);
        $this->assertTrue(Hash::check('12345678', $demoSuad->password));

        // Those with an account in the gym already, a file with no account, and the ended: untouched.
        $this->assertSame($gymUsers + 1, User::where('tenant_id', $gym->id)->count());
        $this->assertSame('hind.r@aloperagym.om', $hind->fresh()->email);
        $this->assertNull($this->asTenant($gym, fn () => Employee::findOrFail($files['صفية']->id)->user_id));

        // She signs in to the gym with the same email and password.
        $this->post(route('login'), ['email' => 'suad@gmail.com', 'password' => '12345678'])->assertRedirect();
        $this->assertAuthenticatedAs($suad);
        $this->post(route('logout'));

        // Run again: nothing more to move.
        $this->assertSame(0, Artisan::call('gym:demo-logins-to-gym'));
        $this->assertSame($gymUsers + 1, User::where('tenant_id', $gym->id)->count());
    }

    public function test_it_refuses_without_a_demo_club(): void
    {
        $this->gymWithStaff();

        $this->assertSame(1, Artisan::call('gym:demo-staff'));
        $this->assertSame(0, Tenant::where('slug', 'demo')->count());
    }

    public function test_the_demo_shows_shifts_the_roster_requests_and_attendance_by_file(): void
    {
        $this->gymWithStaff();
        $demo = $this->buildDemo();

        $this->asTenant($demo, function () {
            $this->assertGreaterThanOrEqual(2, Shift::count());
            $this->assertTrue(ShiftDay::whereDate('date', '<', today())->exists());
            $this->assertTrue(ShiftDay::whereDate('date', '>', today()->addDays(7))->exists());
            $this->assertTrue(ShiftRequest::where('status', ShiftRequest::PENDING)->exists());
            $this->assertGreaterThan(0, StaffAttendance::count());
            $this->assertSame(0, StaffAttendance::whereNull('employee_id')->count());
            // The made-up staff accounts each have their file.
            $this->assertSame(0, User::where('tenant_id', app(TenantContext::class)->id())->whereDoesntHave('employee')->whereHas('role', fn ($q) => $q->where('key', '!=', 'owner'))->count());
        });

        // The demo sync keeps the roster's days ahead (the demo has no scheduled jobs of its own).
        $this->asTenant($demo, fn () => ShiftDay::whereDate('date', '>', today()->addDays(3))->delete());
        Artisan::call('gym:demo-sync');
        $this->asTenant($demo, fn () => $this->assertTrue(ShiftDay::whereDate('date', '>', today()->addDays(7))->exists()));
    }
}
