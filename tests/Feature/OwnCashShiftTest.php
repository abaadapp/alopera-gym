<?php

namespace Tests\Feature;

use App\Core\Auth\SystemRoles;
use App\Core\Auth\SystemRoleSync;
use App\Models\Role;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Finance\Models\CashShift;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The owner's decision (2026-12-09): whoever holds the drawer — the cashier, reception — opens and closes her own cash
 * shift and sees its summary (cash_shifts.own, «ورديتي»). It is not cash_shifts.manage: she never closes another's
 * shift, moves cash to the bank or the safe, or sees the other shifts; the list of every shift and the cash closing
 * report stay with cash_shifts.view / cash_shifts.manage as before. A club that exists gets it on its stored system
 * reception and cashier roles by migration.
 */
class OwnCashShiftTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function key(): string
    {
        return (string) Str::uuid();
    }

    public function test_the_desk_opens_closes_and_sees_only_her_own_shift(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        [$drawer, $bank, $safe] = $this->asTenant($club, fn () => [
            app(ChartOfAccounts::class)->account('cash'),
            app(ChartOfAccounts::class)->account('bank'),
            Account::create(['parent_id' => app(ChartOfAccounts::class)->account('cash_and_banks')->id, 'code' => '1120', 'name' => 'الخزنة', 'type' => 'asset', 'normal_side' => 'debit', 'kind' => 'cash', 'is_active' => true]),
        ]);
        $reception = $this->staff($club, 'reception');
        $cashier = $this->staff($club, 'cashier');

        // The owner holds the safe's shift; reception opens the desk drawer's.
        $this->actingAs($owner)->post(route('club.cash-shifts.store'), ['account_id' => $safe->id, 'opening_float' => '100', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $ownersShift = $this->asTenant($club, fn () => CashShift::sole());
        $this->actingAs($reception)->post(route('club.cash-shifts.store'), ['account_id' => $drawer->id, 'opening_float' => '10', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $shift = $this->asTenant($club, fn () => CashShift::where('opened_by', $reception->id)->sole());

        // The cash she takes is her shift's.
        $invoice = $this->asTenant($club, fn () => app(InvoiceService::class)->issue(null, [['description' => 'خدمة', 'unit_price' => '25']], ['type' => 'other'], 'عميل'));
        $this->actingAs($reception)->post(route('club.payments.store', $invoice), ['amount' => '25', 'method' => 'cash', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame($shift->id, Payment::where('invoice_id', $invoice->id)->sole()->cash_shift_id));

        // «ورديتي»: her open shift with its summary, nothing of the owner's.
        $this->actingAs($reception)->get(route('club.my-cash-shift'))->assertOk()->assertInertia(fn ($page) => $page->component('Finance/CashShifts')
            ->where('mine', true)->where('canManage', false)->where('canOpen', true)
            ->has('open', 1)->where('open.0.id', $shift->id)->where('open.0.summary.expected', '35.000')
            ->has('closed.data', 0)->where('counterAccounts', []));
        $this->actingAs($reception)->get(route('club.cash-shifts.show', $shift))->assertOk();

        // Not the other shifts, not moving cash, not another's closing, not the cash closing report.
        $this->actingAs($reception)->get(route('club.cash-shifts.index'))->assertForbidden();
        $this->actingAs($reception)->get(route('club.cash-shifts.show', $ownersShift))->assertForbidden();
        $this->actingAs($reception)->get(route('club.reports.show', 'cash-shifts'))->assertForbidden();
        $this->actingAs($reception)->post(route('club.cash-shifts.move', $shift), ['direction' => 'out', 'amount' => '5', 'counter_account_id' => $bank->id, 'reason' => 'إيداع', 'client_key' => $this->key()])->assertForbidden();
        $this->actingAs($reception)->post(route('club.cash-shifts.close', $ownersShift), ['counted_cash' => '100', 'client_key' => $this->key()])->assertForbidden();
        $this->actingAs($cashier)->post(route('club.cash-shifts.close', $shift), ['counted_cash' => '35', 'client_key' => $this->key()])->assertForbidden();
        $this->asTenant($club, fn () => $this->assertSame(2, CashShift::where('status', CashShift::OPEN)->count()));

        // She closes her own with the count; it is then among her closed shifts.
        $this->actingAs($reception)->post(route('club.cash-shifts.close', $shift), ['counted_cash' => '35', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame([CashShift::CLOSED, '0.000'], [$shift->fresh()->status, $shift->fresh()->difference]));
        $this->actingAs($reception)->get(route('club.my-cash-shift'))->assertInertia(fn ($page) => $page->has('open', 0)->has('closed.data', 1)->where('closed.data.0.id', $shift->id));

        // The cashier takes the drawer next, the same way; the trainer holds no drawer.
        $this->actingAs($cashier)->post(route('club.cash-shifts.store'), ['account_id' => $drawer->id, 'opening_float' => '35', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $this->actingAs($cashier)->get(route('club.my-cash-shift'))->assertOk()->assertInertia(fn ($page) => $page->has('open', 1)->has('closed.data', 0));
        $trainer = $this->staff($club, 'trainer');
        $this->actingAs($trainer)->get(route('club.my-cash-shift'))->assertForbidden();
        $this->actingAs($trainer)->post(route('club.cash-shifts.store'), ['account_id' => $bank->id, 'opening_float' => '0', 'client_key' => $this->key()])->assertForbidden();
        // Finance reads every shift (cash_shifts.view) and holds no drawer.
        $this->actingAs($this->staff($club, 'finance'))->post(route('club.cash-shifts.store'), ['account_id' => $bank->id, 'opening_float' => '0', 'client_key' => $this->key()])->assertForbidden();

        // Whoever manages shifts still closes any of them.
        $this->actingAs($owner)->post(route('club.cash-shifts.close', $ownersShift), ['counted_cash' => '100', 'client_key' => $this->key()])->assertSessionHasNoErrors();
    }

    public function test_new_clubs_and_existing_ones_give_the_desk_roles_their_own_shift_and_nothing_wider(): void
    {
        $definitions = SystemRoles::definitions();
        // The manager too: she gives staff only roles whose permissions she holds (and may hold the drawer herself).
        foreach ([SystemRoles::RECEPTION, SystemRoles::CASHIER, SystemRoles::MANAGER] as $key) {
            $this->assertContains('cash_shifts.own', $definitions[$key]['permissions'], $key);
            $this->assertNotContains('cash_shifts.manage', $definitions[$key]['permissions'], $key);
            $this->assertNotContains('cash_shifts.view', $definitions[$key]['permissions'], $key);
        }
        foreach ([SystemRoles::FINANCE, SystemRoles::TRAINER, SystemRoles::NUTRITIONIST] as $key) {
            $this->assertNotContains('cash_shifts.own', $definitions[$key]['permissions'], $key);
        }

        // A club as it was: its stored reception, cashier and manager without it (the cashier with one taken off by the owner).
        $club = $this->club();
        $this->asTenant($club, function () {
            foreach ([SystemRoles::RECEPTION, SystemRoles::MANAGER] as $key) {
                Role::where('key', $key)->update(['permissions' => json_encode(array_values(array_diff(SystemRoles::definitions()[$key]['permissions'], ['cash_shifts.own'])))]);
            }
            Role::where('key', SystemRoles::CASHIER)->update(['permissions' => json_encode(['pos.sell', 'members.view'])]);
            Role::create(['key' => 'desk_custom', 'name' => 'مكتب', 'permissions' => ['pos.sell'], 'is_system' => false]);
        });

        $migration = require database_path('migrations/2026_12_09_000300_grant_own_cash_shift_to_desk_roles.php');
        $migration->up();

        $roles = $this->asTenant($club, fn () => Role::pluck('permissions', 'key'));
        $this->assertContains('cash_shifts.own', $roles[SystemRoles::RECEPTION]);
        $this->assertSame(['pos.sell', 'members.view', 'cash_shifts.own'], $roles[SystemRoles::CASHIER], 'only the new one: what the owner took off stays off');
        $this->assertContains('cash_shifts.own', $roles[SystemRoles::MANAGER]);
        $this->assertNotContains('cash_shifts.own', $roles[SystemRoles::FINANCE]);
        $this->assertSame(['pos.sell'], $roles['desk_custom']);
        $this->assertSame(3, DB::table('audit_logs')->where('tenant_id', $club->id)->where('event', 'roles.synced')->count());

        // Again: nothing more to do. Then the later grant a deploy runs after it (the notes board, 2026-12-12) and the
        // sync by hand: nothing more to do either.
        $before = DB::table('audit_logs')->count();
        $migration->up();
        $this->assertSame($before, DB::table('audit_logs')->count());
        (require database_path('migrations/2026_12_12_000200_grant_team_notes.php'))->up();
        $before = DB::table('audit_logs')->count();
        $this->assertSame('unchanged', app(SystemRoleSync::class)->sync($club)[SystemRoles::CASHIER]);
        $this->assertSame($before, DB::table('audit_logs')->count());
    }
}
