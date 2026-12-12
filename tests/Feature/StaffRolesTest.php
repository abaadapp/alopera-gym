<?php

namespace Tests\Feature;

use App\Core\Auth\SystemRoles;
use App\Core\Auth\SystemRoleSync;
use App\Models\Role;
use App\Models\Tenant;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The club's staff roles (December 2026, docs/PERMISSIONS.md): reception works the day without the financial figures,
 * the trainer only views, and the nutritionist sees only the nutrition subscribers assigned to her. Everything is
 * checked on the server: the status of each page, the data in the answers, and the stored roles' sync.
 */
class StaffRolesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** @return array<string, array{string, string, int, 3?: array<string, mixed>}> */
    public static function pages(): array
    {
        return [
            // Reception: the day's work.
            'reception: its screen' => ['reception', 'club.reception', 200],
            'reception: members' => ['reception', 'club.members.index', 200],
            'reception: registers members' => ['reception', 'club.members.create', 200],
            'reception: memberships' => ['reception', 'club.memberships.index', 200],
            'reception: views the plans' => ['reception', 'club.plans.index', 200],
            'reception: classes' => ['reception', 'club.sessions.index', 200],
            'reception: schedule' => ['reception', 'club.schedule.index', 200],
            'reception: personal training' => ['reception', 'club.pt.index', 200],
            'reception: training and nutrition packages' => ['reception', 'club.pt-packages.index', 200],
            'reception: check-ins' => ['reception', 'club.checkins.index', 200],
            'reception: point of sale' => ['reception', 'club.pos.index', 200],
            'reception: invoices' => ['reception', 'club.invoices.index', 200],
            'reception: issues an invoice' => ['reception', 'club.invoices.create', 200],
            'reception: payments' => ['reception', 'club.payments.index', 200],
            'reception: gifts' => ['reception', 'club.gifts.index', 200],
            // Reception: never.
            'reception: no dashboard' => ['reception', 'club.dashboard', 302],
            'reception: no financial report' => ['reception', 'club.reports.show', 403, ['report' => 'finance']],
            'reception: no books' => ['reception', 'club.finance.summary', 403],
            'reception: no expenses' => ['reception', 'club.expenses.index', 403],
            'reception: no payroll' => ['reception', 'club.payroll.index', 403],
            'reception: no employees' => ['reception', 'club.employees.index', 403],
            'reception: no users' => ['reception', 'club.users.index', 403],
            'reception: no roles' => ['reception', 'club.roles.index', 403],
            'reception: no settings' => ['reception', 'club.settings.edit', 403],
            'reception: no sales figures' => ['reception', 'club.sales.summary', 403],
            'reception: no dues' => ['reception', 'club.dues', 403],
            'reception: no coupons' => ['reception', 'club.coupons.index', 403],
            'reception: no nutrition page' => ['reception', 'club.nutrition.index', 403],
            // Trainer: view only.
            'trainer: her screen' => ['trainer', 'club.trainer', 200],
            'trainer: members' => ['trainer', 'club.members.index', 200],
            'trainer: memberships' => ['trainer', 'club.memberships.index', 200],
            'trainer: plans' => ['trainer', 'club.plans.index', 200],
            'trainer: timetable' => ['trainer', 'club.schedule.index', 200],
            'trainer: classes' => ['trainer', 'club.sessions.index', 200],
            'trainer: personal training' => ['trainer', 'club.pt.index', 200],
            'trainer: packages' => ['trainer', 'club.pt-packages.index', 200],
            'trainer: no dashboard' => ['trainer', 'club.dashboard', 302],
            'trainer: no invoices' => ['trainer', 'club.invoices.index', 403],
            'trainer: no financial report' => ['trainer', 'club.reports.show', 403, ['report' => 'finance']],
            'trainer: no books' => ['trainer', 'club.finance.summary', 403],
            'trainer: no payroll' => ['trainer', 'club.payroll.index', 403],
            'trainer: no users' => ['trainer', 'club.users.index', 403],
            'trainer: no roles' => ['trainer', 'club.roles.index', 403],
            'trainer: no settings' => ['trainer', 'club.settings.index', 403],
            'trainer: no point of sale' => ['trainer', 'club.pos.index', 403],
            'trainer: no member form' => ['trainer', 'club.members.create', 403],
            'trainer: no nutrition page' => ['trainer', 'club.nutrition.index', 403],
            // Nutritionist: her page only.
            'nutritionist: her page' => ['nutritionist', 'club.nutrition.index', 200],
            'nutritionist: no dashboard' => ['nutritionist', 'club.dashboard', 302],
            'nutritionist: no members' => ['nutritionist', 'club.members.index', 403],
            'nutritionist: no member search' => ['nutritionist', 'club.members.search', 403],
            'nutritionist: no member export' => ['nutritionist', 'club.members.export', 403],
            'nutritionist: no memberships' => ['nutritionist', 'club.memberships.index', 403],
            'nutritionist: no personal training' => ['nutritionist', 'club.pt.index', 403],
            'nutritionist: no invoices' => ['nutritionist', 'club.invoices.index', 403],
            'nutritionist: no payments' => ['nutritionist', 'club.payments.index', 403],
            'nutritionist: no reports' => ['nutritionist', 'club.reports.index', 403],
            'nutritionist: no financial report' => ['nutritionist', 'club.reports.show', 403, ['report' => 'finance']],
            'nutritionist: no books' => ['nutritionist', 'club.finance.summary', 403],
            'nutritionist: no payroll' => ['nutritionist', 'club.payroll.index', 403],
            'nutritionist: no employees' => ['nutritionist', 'club.employees.index', 403],
            'nutritionist: no users' => ['nutritionist', 'club.users.index', 403],
            'nutritionist: no roles' => ['nutritionist', 'club.roles.index', 403],
            'nutritionist: no settings' => ['nutritionist', 'club.settings.index', 403],
            'nutritionist: no point of sale' => ['nutritionist', 'club.pos.index', 403],
            'nutritionist: no reception' => ['nutritionist', 'club.reception', 403],
            'nutritionist: no classes' => ['nutritionist', 'club.sessions.index', 403],
        ];
    }

    #[DataProvider('pages')]
    public function test_each_role_opens_its_pages_and_no_other(string $role, string $route, int $status, array $params = []): void
    {
        $club = $this->club();
        $this->actingAs($this->staff($club, $role))->get(route($route, $params))->assertStatus($status);
    }

    public function test_each_role_lands_on_its_own_home(): void
    {
        $club = $this->club();
        $this->actingAs($this->staff($club, 'reception'))->get(route('club.dashboard'))->assertRedirect(route('club.reception'));
        $this->actingAs($this->staff($club, 'trainer'))->get(route('club.dashboard'))->assertRedirect(route('club.trainer'));
        $this->actingAs($this->staff($club, 'nutritionist'))->get(route('club.dashboard'))->assertRedirect(route('club.nutrition.index'));
        $this->assertSame('أخصائية التغذية', $this->asTenant($club, fn () => Role::where('key', SystemRoles::NUTRITIONIST)->value('name')));
    }

    // ─── Reception ────────────────────────────────────────────────────────

    public function test_reception_issues_an_invoice_and_records_a_payment_but_sees_no_takings(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->post(route('club.invoices.store'), [
            'customer_mode' => 'new', 'customer_name' => 'عميلة', 'customer_phone' => '96891234567',
            'issue_date' => today()->toDateString(), 'due_date' => today()->addDays(7)->toDateString(), 'payment_terms_days' => 7,
            'lines' => [['description' => 'خدمة', 'quantity' => 1, 'unit_price' => 30]],
            'issue' => 1, 'payment_method' => 'credit', 'client_key' => 'reception-claim-1',
        ])->assertSessionHasNoErrors();
        $invoice = $this->asTenant($club, fn () => Invoice::where('customer_name', 'عميلة')->sole());

        $this->actingAs($reception)->post(route('club.payments.store', $invoice), ['amount' => '30', 'method' => 'cash', 'client_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $this->assertSame(Invoice::PAID, $this->asTenant($club, fn () => $invoice->fresh()->status));

        // The invoices list: rows yes, the club's figures (sold, collected, owed, owed back) no.
        $this->actingAs($reception)->get(route('club.invoices.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Finance/Invoices/Index')->where('totals', null)->where('summary', null)->has('invoices.data', 1));
        // The desk: today's collections are a takings figure.
        $this->actingAs($reception)->get(route('club.reception'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('stats.collected', null));
        // The till's receipts: each receipt's amount (the payments screen's permission), not the day's total.
        $this->actingAs($reception)->get(route('club.pos.receipts'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('total', null));
        // The website orders' page: the counts, not what was sold.
        $this->actingAs($reception)->get(route('club.sales.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('totals.sold', null)->where('totals.website_sold', null));
        // The money reports and undoing money stay closed.
        $this->actingAs($reception)->get(route('club.reports.show', 'finance'))->assertForbidden();
        $this->actingAs($reception)->post(route('club.invoices.void', $invoice), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($reception)->post(route('club.credit-notes.store', $invoice), [])->assertForbidden();

        // The owner still sees every figure.
        $owner = $this->owner($club);
        $this->actingAs($owner)->get(route('club.invoices.index'))
            ->assertInertia(fn (Assert $page) => $page->where('totals.receivable', '0.000')->where('summary.collected', '30.000'));
        $this->actingAs($owner)->get(route('club.reception'))
            ->assertInertia(fn (Assert $page) => $page->has('stats.collected'));
    }

    public function test_reception_sells_a_nutrition_package_but_does_not_change_packages_or_plans(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $reception = $this->staff($club, 'reception');
        $member = $this->member($club);
        $package = $this->asTenant($club, fn () => PtPackage::create(['name' => 'تغذية شهرية', 'service' => 'nutrition', 'sessions_count' => 4, 'price' => 30, 'validity_days' => 30]));

        $this->actingAs($reception)->post(route('club.pt.store', $member), ['pt_package_id' => $package->id, 'payment_method' => 'cash'])->assertRedirect();
        $this->assertSame(PtSubscription::ACTIVE, $this->asTenant($club, fn () => PtSubscription::sole()->status));

        $this->actingAs($reception)->post(route('club.pt-packages.store'), ['name' => 'X', 'sessions_count' => 1, 'session_minutes' => 60, 'price' => 1, 'validity_days' => 1])->assertForbidden();
        $this->actingAs($reception)->put(route('club.pt-packages.update', $package), ['name' => 'X', 'sessions_count' => 1, 'session_minutes' => 60, 'price' => 1, 'validity_days' => 1])->assertForbidden();
        $this->actingAs($reception)->post(route('club.plans.store'), ['name' => 'X'])->assertForbidden();
    }

    // ─── Trainer ──────────────────────────────────────────────────────────

    public function test_trainer_views_but_cannot_sell_or_edit(): void
    {
        $club = $this->club();
        $user = $this->staff($club, 'trainer');
        $member = $this->member($club);
        $plan = $this->plan($club);
        $package = $this->asTenant($club, fn () => PtPackage::create(['name' => 'PT 4', 'sessions_count' => 4, 'price' => 40, 'validity_days' => 30]));

        $this->actingAs($user)->get(route('club.members.show', $member))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('invoices', [])->where('payments', [])->where('ptPackages', []));

        $this->actingAs($user)->post(route('club.memberships.store', $member), ['membership_plan_id' => $plan->id])->assertForbidden();
        $this->actingAs($user)->post(route('club.pt.store', $member), ['pt_package_id' => $package->id, 'payment_method' => 'cash'])->assertForbidden();
        $this->actingAs($user)->put(route('club.members.update', $member), ['full_name' => 'X'])->assertForbidden();
        $this->actingAs($user)->post(route('club.members.store'), $this->healthForm() + ['full_name' => 'X'])->assertForbidden();
        $this->actingAs($user)->post(route('club.plans.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($user)->put(route('club.pt-packages.update', $package), ['name' => 'X'])->assertForbidden();
        $this->actingAs($user)->post(route('club.checkins.store'), ['member_id' => $member->id])->assertForbidden();
        $this->actingAs($user)->post(route('club.invoices.store'), [])->assertForbidden();
    }

    public function test_trainer_sees_only_her_own_personal_training_without_prices(): void
    {
        $club = $this->club();
        $user = $this->staff($club, 'trainer');
        [$mine, $other] = $this->asTenant($club, fn () => [
            Trainer::create(['name' => 'Mine', 'user_id' => $user->id]),
            Trainer::create(['name' => 'Other']),
        ]);
        $this->subscription($club, $this->member($club), $mine, 'training');
        $this->subscription($club, $this->member($club), $other, 'training');

        $this->actingAs($user)->get(route('club.pt.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 1)->where('subscriptions.data.0.trainer', 'Mine')->where('subscriptions.data.0.price', null));
        $this->actingAs($this->staff($club, 'reception'))->get(route('club.pt.index'))
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 2));

        $subscription = $this->asTenant($club, fn () => PtSubscription::where('trainer_id', $mine->id)->sole());
        $this->actingAs($user)->post(route('club.pt.schedule', $subscription), ['starts_at' => now()->addDay()->toDateTimeString()])->assertForbidden();
    }

    // ─── Nutritionist ─────────────────────────────────────────────────────

    public function test_nutritionist_sees_only_her_assigned_nutrition_subscribers(): void
    {
        $club = $this->club();
        $user = $this->staff($club, 'nutritionist');
        [$her, $colleague, $coach] = $this->asTenant($club, fn () => [
            Trainer::create(['name' => 'أخصائية', 'user_id' => $user->id]),
            Trainer::create(['name' => 'زميلة']),
            Trainer::create(['name' => 'مدربة']),
        ]);
        $mine = $this->member($club, ['full_name' => 'مشتركتي']);
        $notMine = $this->member($club, ['full_name' => 'مشتركة زميلتي']);
        $training = $this->member($club, ['full_name' => 'متدربة']);
        $outsider = $this->member($club, ['full_name' => 'عضوة أخرى']);
        $own = $this->subscription($club, $mine, $her, 'nutrition');
        $colleagues = $this->subscription($club, $notMine, $colleague, 'nutrition');
        // A training package assigned to her record is not a nutrition subscription.
        $trainingSub = $this->subscription($club, $training, $her, 'training');
        $this->subscription($club, $training, $coach, 'training');

        $this->actingAs($user)->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Gym/Nutrition/Index')
                ->has('subscriptions.data', 1)
                ->where('subscriptions.data.0.id', $own->id)
                ->where('subscriptions.data.0.member.name', 'مشتركتي')
                ->where('subscriptions.data.0.member.phone', $mine->phone)
                ->where('subscriptions.data.0.package', 'nutrition package')
                ->where('subscriptions.data.0.status', 'active')
                ->where('subscriptions.data.0.remaining', 4)
                ->has('subscriptions.data.0.starts_on')
                ->has('subscriptions.data.0.expires_on')
                ->missing('subscriptions.data.0.price')
                ->missing('subscriptions.data.0.invoice_id'));
        $this->actingAs($user)->get(route('club.nutrition.index', ['status' => 'all']))
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 1));

        // Her subscriber opens; anyone else's (a colleague's, a training one) is not found.
        $this->actingAs($user)->get(route('club.nutrition.show', $own->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('subscription.member.name', 'مشتركتي')->missing('subscription.price'));
        $this->actingAs($user)->get(route('club.nutrition.show', $colleagues->id))->assertNotFound();
        $this->actingAs($user)->get(route('club.nutrition.show', $trainingSub->id))->assertNotFound();

        // No member profile, search, export or JSON reaches any member — hers neither (her page has what she needs).
        foreach ([$mine, $notMine, $outsider] as $member) {
            $this->actingAs($user)->get(route('club.members.show', $member))->assertForbidden();
            $this->actingAs($user)->get(route('club.members.photo', $member))->assertForbidden();
            $this->actingAs($user)->get(route('club.members.edit', $member))->assertForbidden();
        }
        $this->actingAs($user)->getJson(route('club.members.search', ['q' => 'مشتركة']))->assertForbidden();
        $this->actingAs($user)->getJson(route('club.search', ['q' => 'مشتركة']))->assertOk()->assertExactJson(['groups' => []]);
        $this->actingAs($user)->get(route('club.members.export'))->assertForbidden();
        $this->actingAs($user)->get(route('club.memberships.export'))->assertForbidden();
        $this->actingAs($user)->get(route('club.reports.export', 'finance'))->assertForbidden();

        // Searching her page stays inside her scope.
        $this->actingAs($user)->get(route('club.nutrition.index', ['status' => 'all', 'q' => 'زميلتي']))
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 0));
    }

    public function test_a_nutritionist_not_linked_to_a_record_sees_nobody_and_view_all_sees_every_nutrition_subscriber(): void
    {
        $club = $this->club();
        [$a, $b] = $this->asTenant($club, fn () => [Trainer::create(['name' => 'A']), Trainer::create(['name' => 'B'])]);
        $this->subscription($club, $this->member($club), $a, 'nutrition');
        $this->subscription($club, $this->member($club), $b, 'nutrition');
        $this->subscription($club, $this->member($club), $a, 'training');

        $this->actingAs($this->staff($club, 'nutritionist'))->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 0)->where('linked', false));

        $lead = $this->staff($club, 'nutritionist');
        $lead->forceFill(['custom_permissions' => ['nutrition.view_all']])->save();
        $this->actingAs($lead)->get(route('club.nutrition.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 2)->where('all', true));
    }

    // ─── The stored roles of a club that already exists ───────────────────

    public function test_the_sync_updates_the_stored_system_roles_once_audited_and_leaves_custom_ones_alone(): void
    {
        $club = $this->club();
        // The club as it was before: reception and trainer as stored then (plus a grant reception must not hold), no
        // nutritionist role, a custom role and a personal list.
        $custom = $this->asTenant($club, function () {
            Role::where('key', SystemRoles::RECEPTION)->update(['permissions' => json_encode([
                'members.view', 'members.manage', 'members.documents', 'memberships.view', 'memberships.sell', 'memberships.freeze',
                'classes.view', 'bookings.manage', 'attendance.mark', 'checkin.perform', 'checkin.view',
                'invoices.view', 'invoices.manage', 'payments.record', 'pos.sell', 'orders.manage', 'papers.print',
                'whatsapp.view_assigned', 'whatsapp.reply', 'whatsapp.send', 'dashboard.view', 'reports.financial',
            ]), 'description' => 'تسجيل الدخول والحجوزات وبيع العضويات والمنتجات وتحصيل الدفعات وتسليم طلبات الموقع.']);
            Role::where('key', SystemRoles::TRAINER)->update(['permissions' => json_encode(['classes.view', 'attendance.mark'])]);
            Role::where('key', SystemRoles::NUTRITIONIST)->delete();

            return Role::create(['key' => 'custom_desk', 'name' => 'مكتب', 'permissions' => ['members.view', 'dashboard.view'], 'is_system' => false]);
        });
        $person = $this->staff($club, 'reception');
        $person->forceFill(['custom_permissions' => ['members.view', 'dashboard.view']])->save();

        $result = app(SystemRoleSync::class)->sync($club);
        $this->assertSame('updated', $result[SystemRoles::RECEPTION]);
        $this->assertSame('updated', $result[SystemRoles::TRAINER]);
        $this->assertSame('created', $result[SystemRoles::NUTRITIONIST]);

        $roles = $this->asTenant($club, fn () => Role::pluck('permissions', 'key'));
        foreach (['pt.sell', 'pt.sessions', 'pt.view', 'plans.view', 'gifts.view', 'gifts.create', 'gifts.redeem', 'whatsapp.reply'] as $perm) {
            $this->assertContains($perm, $roles[SystemRoles::RECEPTION]);
        }
        $this->assertNotContains('dashboard.view', $roles[SystemRoles::RECEPTION]);
        $this->assertNotContains('reports.financial', $roles[SystemRoles::RECEPTION]);
        $this->assertEqualsCanonicalizing(SystemRoles::definitions()[SystemRoles::TRAINER]['permissions'], $roles[SystemRoles::TRAINER]);
        $this->assertSame(SystemRoles::definitions()[SystemRoles::NUTRITIONIST]['permissions'], $roles[SystemRoles::NUTRITIONIST]);
        $this->assertContains('nutrition.view_all', $roles[SystemRoles::MANAGER]);
        $this->assertSame(['members.view', 'dashboard.view'], $roles['custom_desk']);
        $this->assertSame(['members.view', 'dashboard.view'], $person->fresh()->custom_permissions);
        $this->assertSame(SystemRoles::definitions()[SystemRoles::RECEPTION]['description'], $this->asTenant($club, fn () => Role::where('key', SystemRoles::RECEPTION)->value('description')));
        $this->assertSame($custom->id, $this->asTenant($club, fn () => Role::where('key', 'custom_desk')->value('id')));

        // Audited: the summary of each change, and the role's own before and after.
        $events = DB::table('audit_logs')->where('tenant_id', $club->id)->where('event', 'roles.synced')->get();
        $this->assertCount(3, $events->filter(fn ($e) => in_array(json_decode($e->properties, true)['role'], [SystemRoles::RECEPTION, SystemRoles::TRAINER, SystemRoles::NUTRITIONIST], true)));
        $reception = json_decode($events->first(fn ($e) => json_decode($e->properties, true)['role'] === SystemRoles::RECEPTION)->properties, true);
        $this->assertEqualsCanonicalizing(['dashboard.view', 'reports.financial'], $reception['removed']);
        $this->assertTrue(DB::table('audit_logs')->where('tenant_id', $club->id)->where('event', 'role.updated')->exists());

        // A second run changes nothing and writes nothing.
        $before = DB::table('audit_logs')->count();
        $this->artisan('gym:sync-roles')->assertSuccessful();
        $this->assertSame(['reception' => 'unchanged', 'trainer' => 'unchanged', 'nutritionist' => 'unchanged', 'manager' => 'unchanged', 'cashier' => 'unchanged'], app(SystemRoleSync::class)->sync($club));
        $this->assertSame($before, DB::table('audit_logs')->count());
    }

    public function test_the_migration_updates_an_existing_club_the_same_way_and_audits_it(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            Role::where('key', SystemRoles::RECEPTION)->update(['permissions' => json_encode(['members.view', 'checkin.perform', 'dashboard.view', 'payments.refund'])]);
            Role::where('key', SystemRoles::TRAINER)->update(['permissions' => json_encode(['classes.view', 'attendance.mark'])]);
            Role::where('key', SystemRoles::NUTRITIONIST)->delete();
            Role::create(['key' => 'custom_x', 'name' => 'X', 'permissions' => ['dashboard.view'], 'is_system' => false]);
        });

        $migration = require database_path('migrations/2026_12_02_000100_staff_roles_reception_trainer_nutritionist.php');
        $migration->up();

        $roles = $this->asTenant($club, fn () => Role::pluck('permissions', 'key'));
        $this->assertContains('pt.sell', $roles[SystemRoles::RECEPTION]);
        $this->assertContains('checkin.perform', $roles[SystemRoles::RECEPTION]);
        $this->assertNotContains('dashboard.view', $roles[SystemRoles::RECEPTION]);
        $this->assertNotContains('payments.refund', $roles[SystemRoles::RECEPTION]);
        $this->assertEqualsCanonicalizing(SystemRoles::definitions()[SystemRoles::TRAINER]['permissions'], $roles[SystemRoles::TRAINER]);
        $this->assertSame(SystemRoles::definitions()[SystemRoles::NUTRITIONIST]['permissions'], $roles[SystemRoles::NUTRITIONIST]);
        $this->assertSame(['dashboard.view'], $roles['custom_x']);
        $this->assertSame(3, DB::table('audit_logs')->where('tenant_id', $club->id)->where('event', 'roles.synced')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('tenant_id', $club->id)->where('event', 'role.updated')->where('subject_type', 'Role')->count());

        // Run again (and the command after it): nothing more to do.
        $before = DB::table('audit_logs')->count();
        $migration->up();
        $this->assertSame(['reception' => 'unchanged', 'trainer' => 'unchanged', 'nutritionist' => 'unchanged', 'manager' => 'unchanged', 'cashier' => 'unchanged'], app(SystemRoleSync::class)->sync($club));
        $this->assertSame($before, DB::table('audit_logs')->count());
    }

    private function subscription(Tenant $club, Member $member, Trainer $trainer, string $service): PtSubscription
    {
        return $this->asTenant($club, function () use ($member, $trainer, $service) {
            $package = PtPackage::create(['name' => "{$service} package", 'service' => $service, 'sessions_count' => 4, 'price' => 40, 'validity_days' => 30]);
            $subscription = app(PtService::class)->sell($member, $package, $trainer);
            app(PaymentService::class)->record($subscription->invoice()->first(), $subscription->price, 'cash');

            return $subscription->fresh();
        });
    }
}
