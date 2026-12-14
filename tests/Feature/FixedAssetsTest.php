<?php

namespace Tests\Feature;

use App\Core\Auth\PermissionRegistry;
use App\Core\Auth\SystemRoles;
use App\Models\Branch;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Models\FixedAsset;
use App\Modules\Finance\Models\FixedAssetAlert;
use App\Modules\Finance\Models\FixedAssetMaintenance;
use App\Modules\Finance\Services\FixedAssetAlerts;
use App\Modules\Inventory\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The fixed assets register (2026-12-11, Part B): assets with their number, supplier and file; edit and retire; the
 * maintenance log moving the next date; warranty and maintenance alerts once each, by branch; the two permissions.
 */
class FixedAssetsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @param array<string, mixed> $data */
    private function addAsset(Tenant $club, User $user, array $data = []): FixedAsset
    {
        $this->actingAs($user)->post(route('club.fixed-assets.store'), $data + [
            'name' => 'جهاز المشي', 'category' => 'أجهزة رياضية', 'location' => 'صالة الكارديو', 'serial_number' => 'TM-100',
            'purchase_date' => today()->subYear()->toDateString(), 'cost' => '1250.500', 'status' => FixedAsset::IN_SERVICE,
        ])->assertSessionHasNoErrors();

        return $this->asTenant($club, fn () => FixedAsset::latest('id')->firstOrFail());
    }

    /** @param list<string> $permissions */
    private function roleWith(Tenant $club, array $permissions, array $attributes = []): User
    {
        $role = $this->asTenant($club, fn () => Role::create(['key' => 'custom_'.uniqid(), 'name' => 'Custom', 'permissions' => $permissions]));
        $user = $this->staff($club, 'reception', $attributes);
        $user->forceFill(['role_id' => $role->id])->save();

        return $user;
    }

    public function test_the_owner_adds_an_asset_numbered_in_turn_with_its_file_on_the_private_disk(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $first = $this->addAsset($club, $owner, ['file' => UploadedFile::fake()->create('invoice.pdf', 80, 'application/pdf')]);
        $second = $this->addAsset($club, $owner, ['name' => 'الدراجة الثابتة']);

        $this->assertSame('AST-0001', $first->number);
        $this->assertSame('AST-0002', $second->number);
        $this->assertSame('1250.500', $first->cost);
        $this->assertSame(FixedAsset::IN_SERVICE, $first->status);
        $this->assertSame($owner->id, $first->created_by);
        Storage::disk('local')->assertExists($first->file_path);
        $this->assertStringStartsWith('tenants/'.$club->id.'/fixed-assets/', $first->file_path);
        $this->actingAs($owner)->get(route('club.fixed-assets.file', $first))->assertOk();
        $this->actingAs($owner)->get(route('club.fixed-assets.file', $second))->assertNotFound();
    }

    public function test_an_asset_is_validated(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.fixed-assets.store'), [
            'name' => '', 'cost' => '-1', 'status' => 'lost', 'maintenance_interval_months' => 6,
            'purchase_date' => today()->addDay()->toDateString(),
            'file' => UploadedFile::fake()->create('script.exe', 10, 'application/octet-stream'),
        ])->assertSessionHasErrors(['name', 'cost', 'status', 'next_maintenance_on', 'purchase_date', 'file']);
        // Retired is reached only by retiring, with a reason.
        $this->actingAs($owner)->post(route('club.fixed-assets.store'), ['name' => 'مكيف', 'cost' => '200', 'status' => FixedAsset::RETIRED])->assertSessionHasErrors('status');

        $this->asTenant($club, fn () => $this->assertSame(0, FixedAsset::count()));
    }

    public function test_a_supplier_of_another_club_is_refused_and_one_of_this_club_is_kept(): void
    {
        $club = $this->club();
        $other = $this->club('Other');
        $owner = $this->owner($club);
        $foreign = $this->asTenant($other, fn () => Supplier::create(['name' => 'مورد آخر']));
        $ours = $this->asTenant($club, fn () => Supplier::create(['name' => 'مورد الأجهزة']));

        $this->actingAs($owner)->post(route('club.fixed-assets.store'), ['name' => 'جهاز', 'cost' => '10', 'status' => FixedAsset::IN_SERVICE, 'supplier_id' => $foreign->id])
            ->assertSessionHasErrors('supplier_id');
        $this->asTenant($club, fn () => $this->assertSame(0, FixedAsset::count()));

        $asset = $this->addAsset($club, $owner, ['supplier_id' => $ours->id, 'supplier_name' => 'ignored']);
        $this->assertSame($ours->id, $asset->supplier_id);
        $this->assertNull($asset->supplier_name, 'a linked supplier needs no free name');

        $named = $this->addAsset($club, $owner, ['supplier_name' => 'محل السوق']);
        $this->assertNull($named->supplier_id);
        $this->assertSame('محل السوق', $named->supplier_name);
    }

    public function test_an_asset_is_edited_and_its_file_replaced(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $asset = $this->addAsset($club, $owner);

        $this->actingAs($owner)->post(route('club.fixed-assets.update', $asset), [
            'name' => 'جهاز المشي الكبير', 'category' => 'أجهزة رياضية', 'cost' => '1300', 'status' => FixedAsset::UNDER_MAINTENANCE,
            'warranty_until' => today()->addMonths(6)->toDateString(), 'maintenance_interval_months' => 3, 'next_maintenance_on' => today()->addMonth()->toDateString(),
            'file' => UploadedFile::fake()->image('photo.jpg'),
        ])->assertSessionHasNoErrors();

        $asset = $this->asTenant($club, fn () => $asset->fresh());
        $this->assertSame('جهاز المشي الكبير', $asset->name);
        $this->assertSame('1300.000', $asset->cost);
        $this->assertSame(FixedAsset::UNDER_MAINTENANCE, $asset->status);
        $this->assertSame(3, $asset->maintenance_interval_months);
        $this->assertSame('AST-0001', $asset->number, 'the number never changes');
        Storage::disk('local')->assertExists($asset->file_path);

        $this->actingAs($owner)->post(route('club.fixed-assets.update', $asset), ['name' => '', 'cost' => '1', 'status' => FixedAsset::IN_SERVICE])->assertSessionHasErrors('name');
    }

    public function test_retiring_needs_a_reason_and_a_retired_asset_is_no_longer_edited_or_maintained(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $asset = $this->addAsset($club, $owner);

        $this->actingAs($owner)->post(route('club.fixed-assets.retire', $asset), ['retired_on' => today()->toDateString(), 'retired_reason' => ''])->assertSessionHasErrors('retired_reason');
        $this->actingAs($owner)->post(route('club.fixed-assets.retire', $asset), ['retired_on' => today()->addDay()->toDateString(), 'retired_reason' => 'تلف'])->assertSessionHasErrors('retired_on');
        $this->asTenant($club, fn () => $this->assertSame(FixedAsset::IN_SERVICE, $asset->fresh()->status));

        $this->actingAs($owner)->post(route('club.fixed-assets.retire', $asset), ['retired_on' => today()->toDateString(), 'retired_reason' => 'تلف المحرك'])->assertSessionHasNoErrors();
        $asset = $this->asTenant($club, fn () => $asset->fresh());
        $this->assertSame(FixedAsset::RETIRED, $asset->status);
        $this->assertSame(today()->toDateString(), $asset->retired_on->toDateString());
        $this->assertSame('تلف المحرك', $asset->retired_reason);

        $this->actingAs($owner)->post(route('club.fixed-assets.update', $asset), ['name' => 'x', 'cost' => '1', 'status' => FixedAsset::IN_SERVICE])->assertSessionHasErrors();
        $this->actingAs($owner)->post(route('club.fixed-assets.maintenances.store', $asset), ['done_on' => today()->toDateString(), 'description' => 'تنظيف'])->assertSessionHasErrors();
        $this->asTenant($club, fn () => $this->assertSame('جهاز المشي', $asset->fresh()->name));
        $this->asTenant($club, fn () => $this->assertSame(0, FixedAssetMaintenance::count()));
    }

    public function test_recording_a_maintenance_moves_the_next_date_forward_from_the_day_it_was_done(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $asset = $this->addAsset($club, $owner, [
            'status' => FixedAsset::UNDER_MAINTENANCE, 'maintenance_interval_months' => 3, 'next_maintenance_on' => today()->subDays(5)->toDateString(),
        ]);
        $done = CarbonImmutable::today()->subDays(2);

        $this->actingAs($owner)->post(route('club.fixed-assets.maintenances.store', $asset), ['done_on' => today()->addDay()->toDateString(), 'description' => 'x'])->assertSessionHasErrors('done_on');
        $this->actingAs($owner)->post(route('club.fixed-assets.maintenances.store', $asset), ['done_on' => $done->toDateString(), 'description' => ''])->assertSessionHasErrors('description');
        $this->actingAs($owner)->post(route('club.fixed-assets.maintenances.store', $asset), [
            'done_on' => $done->toDateString(), 'description' => 'تغيير السير وتشحيم', 'cost' => '35.250', 'performed_by' => 'شركة الصيانة',
        ])->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($asset, $done, $owner) {
            $asset->refresh();
            $this->assertSame($done->addMonthsNoOverflow(3)->toDateString(), $asset->next_maintenance_on->toDateString());
            $this->assertSame(FixedAsset::IN_SERVICE, $asset->status, 'maintained: back in service');
            $log = FixedAssetMaintenance::sole();
            $this->assertSame('35.250', $log->cost);
            $this->assertSame($owner->id, $log->recorded_by);
            $this->assertSame($done->toDateString(), $log->done_on->toDateString());
        });

        // Without an interval, the maintenance that was due is done: no next date is invented.
        $once = $this->addAsset($club, $owner, ['next_maintenance_on' => today()->toDateString()]);
        $this->actingAs($owner)->post(route('club.fixed-assets.maintenances.store', $once), ['done_on' => today()->toDateString(), 'description' => 'فحص'])->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertNull($once->fresh()->next_maintenance_on));
    }

    public function test_the_list_filters_and_totals_and_the_details_show_the_log(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $treadmill = $this->addAsset($club, $owner, ['warranty_until' => today()->addDays(20)->toDateString()]);
        $this->addAsset($club, $owner, ['name' => 'مكتب الاستقبال', 'category' => 'أثاث', 'cost' => '300', 'maintenance_interval_months' => 12, 'next_maintenance_on' => today()->addDays(3)->toDateString()]);
        $old = $this->addAsset($club, $owner, ['name' => 'جهاز قديم', 'cost' => '99']);
        $this->actingAs($owner)->post(route('club.fixed-assets.retire', $old), ['retired_on' => today()->toDateString(), 'retired_reason' => 'بيع'])->assertSessionHasNoErrors();

        $this->actingAs($owner)->get(route('club.fixed-assets.index'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Finance/Assets/Index')
            ->has('assets.data', 2)->where('totals.count', 2)->where('totals.cost', '1550.500')
            ->where('categories', ['أثاث', 'أجهزة رياضية']));
        $this->actingAs($owner)->get(route('club.fixed-assets.index', ['status' => 'retired']))->assertInertia(fn ($page) => $page->has('assets.data', 1)->where('totals.cost', '99.000'));
        $this->actingAs($owner)->get(route('club.fixed-assets.index', ['status' => 'all']))->assertInertia(fn ($page) => $page->where('totals.count', 3));
        $this->actingAs($owner)->get(route('club.fixed-assets.index', ['category' => 'أثاث']))->assertInertia(fn ($page) => $page->has('assets.data', 1)->where('assets.data.0.name', 'مكتب الاستقبال'));
        $this->actingAs($owner)->get(route('club.fixed-assets.index', ['warranty' => 'ending']))->assertInertia(fn ($page) => $page->has('assets.data', 1)->where('assets.data.0.id', $treadmill->id));
        $this->actingAs($owner)->get(route('club.fixed-assets.index', ['maintenance' => 'due']))->assertInertia(fn ($page) => $page->has('assets.data', 1)->where('assets.data.0.name', 'مكتب الاستقبال'));

        $this->actingAs($owner)->post(route('club.fixed-assets.maintenances.store', $treadmill), ['done_on' => today()->toDateString(), 'description' => 'فحص دوري'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->get(route('club.fixed-assets.show', $treadmill))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Finance/Assets/Show')->where('asset.number', 'AST-0001')->has('maintenances', 1)->where('maintenances.0.description', 'فحص دوري'));
    }

    public function test_each_alert_is_sent_once_to_whoever_manages_assets(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $viewer = $this->roleWith($club, ['assets.view']);
        $asset = $this->addAsset($club, $owner, [
            'warranty_until' => today()->addDays(40)->toDateString(), 'maintenance_interval_months' => 6, 'next_maintenance_on' => today()->addDays(10)->toDateString(),
        ]);
        $alerts = app(FixedAssetAlerts::class);
        $sent = fn () => $this->asTenant($club, fn () => FixedAssetAlert::orderBy('id')->get()->map(fn ($a) => $a->kind.':'.$a->threshold)->all());

        Artisan::call('finance:asset-alerts');
        $this->assertSame([], $sent(), 'nothing is near yet');

        $run = fn (int $days) => $this->asTenant($club, fn () => $alerts->raise(CarbonImmutable::today()->addDays($days)));
        $run(10);   // warranty in 30, maintenance today
        $run(10);
        $run(11);   // maintenance overdue
        $run(12);
        $run(33);   // warranty in 7
        $run(34);
        $run(41);   // warranty ended: nothing more
        $this->assertSame(['warranty:30', 'maintenance:0', 'maintenance:-1', 'warranty:7'], $sent());

        $bell = fn (User $u) => StaffNotification::withoutGlobalScopes()->where('user_id', $u->id)->where('kind', 'asset')->pluck('text')->all();
        $this->assertCount(4, $bell($owner));
        $this->assertSame([], $bell($viewer), 'viewing is not managing');
        $this->assertStringContainsString('AST-0001', $bell($owner)[0]);

        // A maintenance recorded: the next date moves, and its alerts start again for that date (7 days before, once).
        $this->actingAs($owner)->post(route('club.fixed-assets.maintenances.store', $asset), ['done_on' => today()->toDateString(), 'description' => 'صيانة'])->assertSessionHasNoErrors();
        $next = $this->asTenant($club, fn () => $asset->fresh()->next_maintenance_on);
        $this->asTenant($club, fn () => $alerts->raise(CarbonImmutable::parse($next)->subDays(5)));
        $this->asTenant($club, fn () => $alerts->raise(CarbonImmutable::parse($next)->subDays(4)));
        $this->assertSame(['warranty:30', 'maintenance:0', 'maintenance:-1', 'warranty:7', 'maintenance:7'], $sent());
    }

    public function test_a_retired_asset_raises_no_alerts(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $asset = $this->addAsset($club, $owner, ['warranty_until' => today()->addDays(5)->toDateString(), 'maintenance_interval_months' => 1, 'next_maintenance_on' => today()->toDateString()]);
        $this->actingAs($owner)->post(route('club.fixed-assets.retire', $asset), ['retired_on' => today()->toDateString(), 'retired_reason' => 'بيع'])->assertSessionHasNoErrors();

        Artisan::call('finance:asset-alerts');

        $this->asTenant($club, fn () => $this->assertSame(0, FixedAssetAlert::count()));
    }

    public function test_alerts_reach_only_the_asset_branch_and_club_wide_managers(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        [$main, $khoud] = $this->asTenant($club, fn () => [Branch::where('is_main', true)->firstOrFail(), Branch::create(['name' => 'فرع الخوض', 'is_active' => true])]);
        $khoudManager = $this->roleWith($club, ['assets.view', 'assets.manage'], ['branch_id' => $khoud->id]);
        $mainManager = $this->roleWith($club, ['assets.view', 'assets.manage'], ['branch_id' => $main->id]);
        $this->addAsset($club, $owner, ['branch_id' => $khoud->id, 'warranty_until' => today()->addDays(6)->toDateString()]);

        Artisan::call('finance:asset-alerts');

        $count = fn (User $u) => StaffNotification::withoutGlobalScopes()->where('user_id', $u->id)->where('kind', 'asset')->count();
        $this->assertSame(1, $count($owner));
        $this->assertSame(1, $count($khoudManager));
        $this->assertSame(0, $count($mainManager));

        // The branch's own manager lists and opens only her branch's assets.
        $other = $this->addAsset($club, $owner, ['branch_id' => $main->id]);
        $this->actingAs($khoudManager)->get(route('club.fixed-assets.index'))->assertInertia(fn ($page) => $page->has('assets.data', 1)->where('totals.count', 1));
        $this->actingAs($khoudManager)->get(route('club.fixed-assets.show', $other))->assertNotFound();
        $this->actingAs($khoudManager)->post(route('club.fixed-assets.store'), ['name' => 'x', 'cost' => '1', 'status' => FixedAsset::IN_SERVICE, 'branch_id' => $main->id])->assertSessionHasErrors('branch_id');
    }

    public function test_viewing_and_managing_need_their_permissions(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $asset = $this->addAsset($club, $owner);
        $nobody = $this->roleWith($club, ['members.view']);
        $viewer = $this->roleWith($club, ['assets.view']);

        $this->actingAs($nobody)->get(route('club.fixed-assets.index'))->assertForbidden();
        $this->actingAs($nobody)->get(route('club.fixed-assets.show', $asset))->assertForbidden();

        $this->actingAs($viewer)->get(route('club.fixed-assets.index'))->assertOk()->assertInertia(fn ($page) => $page->where('canManage', false));
        $this->actingAs($viewer)->get(route('club.fixed-assets.show', $asset))->assertOk();
        $this->actingAs($viewer)->post(route('club.fixed-assets.store'), ['name' => 'x', 'cost' => '1', 'status' => FixedAsset::IN_SERVICE])->assertForbidden();
        $this->actingAs($viewer)->post(route('club.fixed-assets.update', $asset), ['name' => 'x', 'cost' => '1', 'status' => FixedAsset::IN_SERVICE])->assertForbidden();
        $this->actingAs($viewer)->post(route('club.fixed-assets.retire', $asset), ['retired_on' => today()->toDateString(), 'retired_reason' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->post(route('club.fixed-assets.maintenances.store', $asset), ['done_on' => today()->toDateString(), 'description' => 'x'])->assertForbidden();

        // Another club's asset does not exist here.
        $other = $this->club('Other');
        $this->actingAs($this->owner($other))->get(route('club.fixed-assets.show', $asset))->assertNotFound();
    }

    public function test_the_permissions_are_registered_and_granted_to_the_manager_and_finance_roles(): void
    {
        foreach (['assets.view', 'assets.manage'] as $permission) {
            $this->assertContains($permission, PermissionRegistry::all());
            $this->assertArrayHasKey($permission, PermissionRegistry::DESCRIPTIONS);
            $this->assertContains($permission, SystemRoles::definitions()[SystemRoles::MANAGER]['permissions']);
            $this->assertContains($permission, SystemRoles::definitions()[SystemRoles::FINANCE]['permissions']);
            $this->assertNotContains($permission, SystemRoles::definitions()[SystemRoles::RECEPTION]['permissions']);
        }

        $club = $this->club();
        $this->asTenant($club, function () {
            foreach ([SystemRoles::MANAGER, SystemRoles::FINANCE] as $key) {
                $role = Role::where('key', $key)->firstOrFail();
                $role->forceFill(['permissions' => array_values(array_diff($role->permissions, ['assets.view', 'assets.manage', 'nutrition.view_all']))])->save();
            }
        });

        (require base_path('database/migrations/2026_12_11_000310_grant_fixed_assets_to_manager_and_finance.php'))->up();

        $this->asTenant($club, function () {
            foreach ([SystemRoles::MANAGER, SystemRoles::FINANCE] as $key) {
                $permissions = Role::where('key', $key)->firstOrFail()->permissions;
                $this->assertContains('assets.view', $permissions);
                $this->assertContains('assets.manage', $permissions);
            }
            $this->assertNotContains('nutrition.view_all', Role::where('key', SystemRoles::MANAGER)->firstOrFail()->permissions, 'what the owner took off stays off');
            $this->assertNotContains('assets.view', Role::where('key', SystemRoles::RECEPTION)->firstOrFail()->permissions);
        });
    }
}
