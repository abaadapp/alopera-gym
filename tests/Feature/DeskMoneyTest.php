<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\Ledger;
use App\Modules\Finance\Models\CashShift;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Services\CashShifts;
use App\Modules\Inventory\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Money at the desk: a card taken at the till while a club-wide user's shift is open belongs to that shift; the cash
 * closing report's columns add up to «المتوقع»; the till sells whole pieces; the membership price preview takes the
 * manual discount the sale will take.
 */
class DeskMoneyTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function key(): string
    {
        return (string) Str::uuid();
    }

    public function test_a_card_taken_at_the_till_belongs_to_the_shift_a_club_wide_user_opened(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        [$drawer, $main] = $this->asTenant($club, fn () => [app(ChartOfAccounts::class)->account('cash'), Branch::where('is_main', true)->firstOrFail()]);
        $product = $this->asTenant($club, fn () => Product::create(['name' => 'Water', 'price' => 2, 'track_stock' => false]));

        // The owner is tied to no branch: the shift is the club's, not a branch's.
        $this->actingAs($owner)->post(route('club.cash-shifts.store'), ['account_id' => $drawer->id, 'opening_float' => '10', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $shift = $this->asTenant($club, fn () => CashShift::sole());
        $this->assertNull($shift->branch_id);

        // The till sells in the club's only branch, by card and in cash.
        $sell = fn (string $method, array $extra = []) => $this->actingAs($owner)->post(route('club.pos.checkout'), [
            'items' => [['product_id' => $product->id, 'quantity' => 3]], 'payment_method' => $method, 'client_key' => $this->key(),
        ] + $extra)->assertSessionHasNoErrors();
        $sell('card', ['card_reference' => 'T-1']);
        $sell('cash');

        $this->asTenant($club, function () use ($shift, $main) {
            $this->assertSame([$main->id], Payment::pluck('branch_id')->unique()->values()->all());
            $this->assertSame([$shift->id], Payment::pluck('cash_shift_id')->unique()->values()->all(), 'both payments belong to the open shift');
            $summary = app(CashShifts::class)->summary($shift);
            $this->assertSame(['6.000', '6.000'], [$summary['methods']['card']['received'] ?? null, $summary['methods']['cash']['received']]);
            // Only cash moves the drawer: 10 + 6.
            $this->assertSame(['6.000', '16.000'], [$summary['cash_received'], $summary['expected']]);
        });
    }

    public function test_a_branch_shift_is_taken_before_the_clubs_and_another_branch_shift_never(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        [$main, $khoud, $front, $back] = $this->asTenant($club, function () {
            $parent = app(ChartOfAccounts::class)->account('cash_and_banks')->id;
            $box = fn (string $code, string $name) => Account::create(['parent_id' => $parent, 'code' => $code, 'name' => $name, 'type' => 'asset', 'normal_side' => 'debit', 'kind' => 'cash', 'is_active' => true]);

            return [Branch::where('is_main', true)->firstOrFail(), Branch::create(['name' => 'فرع الخوض', 'is_active' => true]), $box('1121', 'درج الرئيسي'), $box('1122', 'درج الخوض')];
        });
        $cashier = $this->staff($club, 'cashier', ['branch_id' => $khoud->id]);
        $manager = $this->staff($club, 'manager');

        $this->asTenant($club, function () use ($owner, $cashier, $manager, $main, $khoud, $front, $back) {
            $clubWide = CashShift::create(['branch_id' => null, 'account_id' => $front->id, 'number' => 'S-1', 'status' => CashShift::OPEN, 'opening_float' => 0, 'opened_by' => $owner->id, 'opened_at' => now()]);
            $khoudShift = CashShift::create(['branch_id' => $khoud->id, 'account_id' => $back->id, 'number' => 'S-2', 'status' => CashShift::OPEN, 'opening_float' => 0, 'opened_by' => $cashier->id, 'opened_at' => now()]);
            $card = app(ChartOfAccounts::class)->account('bank');

            Auth::guard('web')->setUser($cashier);
            // Her own shift in her branch; a card in the main branch goes to the club's shift, never to Khoud's.
            $this->assertSame($khoudShift->id, app(CashShifts::class)->current($card, $khoud->id));
            $this->assertSame($clubWide->id, app(CashShifts::class)->current($card, $main->id));

            Auth::guard('web')->setUser($owner);
            // The owner's own (the club's) shift first, wherever the card is taken.
            $this->assertSame($clubWide->id, app(CashShifts::class)->current($card, $khoud->id));
            $this->assertSame($clubWide->id, app(CashShifts::class)->current($card, $main->id));

            // Without the owner's, a card in Khoud goes to Khoud's shift, not to another club-wide one.
            $clubWide->forceFill(['opened_by' => $cashier->id])->save();
            Auth::guard('web')->setUser($manager);
            $this->assertSame($khoudShift->id, app(CashShifts::class)->current($card, $khoud->id));
            $this->assertSame($clubWide->id, app(CashShifts::class)->current($card, $main->id));

            // Taken in no branch: the club's shift, not a branch's.
            $this->assertSame($clubWide->id, app(CashShifts::class)->current($card, null));

            // Cash goes to its own drawer's shift, as before.
            $this->assertSame($khoudShift->id, app(CashShifts::class)->current($back, $main->id));
        });
    }

    public function test_the_cash_closing_report_columns_add_up_to_the_expected_cash(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        [$drawer, $bank] = $this->asTenant($club, fn () => [app(ChartOfAccounts::class)->account('cash'), app(ChartOfAccounts::class)->account('bank')]);

        $this->actingAs($owner)->post(route('club.cash-shifts.store'), ['account_id' => $drawer->id, 'opening_float' => '20', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $shift = $this->asTenant($club, fn () => CashShift::sole());
        $product = $this->asTenant($club, fn () => Product::create(['name' => 'Water', 'price' => 10, 'track_stock' => false]));
        $this->actingAs($owner)->post(route('club.pos.checkout'), ['items' => [['product_id' => $product->id, 'quantity' => 5]], 'payment_method' => 'cash', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('club.expenses.store'), ['description' => 'ماء', 'amount' => '4', 'expense_date' => today()->toDateString(), 'payment_method' => 'cash', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('club.cash-shifts.move', $shift), ['direction' => 'out', 'amount' => '15', 'counter_account_id' => $bank->id, 'reason' => 'إيداع', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        // Money reaching and leaving the drawer by another door (a journal entry): it moves the expected cash too.
        $this->asTenant($club, function () use ($drawer, $bank) {
            $ledger = app(Ledger::class);
            $ledger->post(['date' => now(), 'description' => 'قيد إلى الصندوق'], [['account' => $drawer, 'debit' => '7'], ['account' => $bank, 'credit' => '7']]);
            $ledger->post(['date' => now(), 'description' => 'قيد من الصندوق'], [['account' => $bank, 'debit' => '3'], ['account' => $drawer, 'credit' => '3']]);
        });
        // 20 + 50 − 4 − 15 + 7 − 3
        $this->assertSame('55.000', $this->asTenant($club, fn () => app(CashShifts::class)->summary($shift)['expected']));
        $this->actingAs($owner)->post(route('club.cash-shifts.close', $shift), ['counted_cash' => '55', 'client_key' => $this->key()])->assertSessionHasNoErrors();

        $data = $this->actingAs($owner)->get(route('club.reports.show', ['report' => 'cash-shifts', 'branch' => 'all']))->assertOk()->viewData('page')['props']['data'];
        $table = collect($data['report']['tables'] ?? $data['tables'])->firstWhere('title', 'الورديات');
        $row = array_combine(array_column($table['columns'], 'label'), $table['rows'][0]);
        $this->assertSame(['20.000', '50.000', '4.000', '-15.000', '4.000', '55.000'], [
            $row['الافتتاحي'], $row['مقبوض نقدًا'], $row['مردود ومصروف نقدًا'], $row['نقل النقد (صافٍ)'], $row['حركات أخرى'], $row['المتوقع'],
        ]);
        // opening + received − refunds and expenses ± moved ± other = expected
        $sum = bcadd(bcsub(bcadd($row['الافتتاحي'], $row['مقبوض نقدًا'], 3), $row['مردود ومصروف نقدًا'], 3), bcadd($row['نقل النقد (صافٍ)'], $row['حركات أخرى'], 3), 3);
        $this->assertSame($row['المتوقع'], $sum);
    }

    public function test_the_till_sells_whole_pieces_only(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $product = $this->asTenant($club, fn () => Product::create(['name' => 'Water', 'price' => 2, 'track_stock' => false]));

        foreach (['1.5', '0.5', '0'] as $quantity) {
            $this->actingAs($owner)->post(route('club.pos.checkout'), ['items' => [['product_id' => $product->id, 'quantity' => $quantity]], 'payment_method' => 'cash', 'client_key' => $this->key()])
                ->assertSessionHasErrors('items.0.quantity');
        }
        $this->assertSame(0, $this->asTenant($club, fn () => Payment::count()));
        $this->actingAs($owner)->post(route('club.pos.checkout'), ['items' => [['product_id' => $product->id, 'quantity' => 2]], 'payment_method' => 'cash', 'client_key' => $this->key()])->assertSessionHasNoErrors();
    }

    public function test_the_membership_price_preview_takes_the_manual_discount_as_the_sale_does(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $plan = $this->plan($club, ['price' => 60, 'signup_fee' => 5]);
        $member = $this->member($club);
        $quote = fn ($user, array $query) => $this->actingAs($user)->getJson(route('club.memberships.quote', ['member_id' => $member->id, 'membership_plan_id' => $plan->id] + $query))->assertOk();

        $quote($owner, [])->assertJson(['discount' => '0.000', 'total' => '65.000', 'discount_error' => null]);
        // 60 + 5 − 10: what the sale charges.
        $quote($owner, ['discount' => '10'])->assertJson(['discount' => '10.000', 'total' => '55.000', 'discount_error' => null]);
        $quote($owner, ['discount' => '61'])->assertJson(['discount_error' => 'الخصم أكبر من سعر الباقة.']);
        // Who may not give a discount is shown the price without it (the sale refuses it).
        $quote($this->staff($club, 'reception'), ['discount' => '10'])->assertJson(['discount' => '0.000', 'total' => '65.000']);

        $this->actingAs($owner)->post(route('club.memberships.store', $member), [
            'membership_plan_id' => $plan->id, 'mode' => 'new', 'discount' => '10', 'payment_method' => 'cash', 'client_key' => $this->key(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('55.000', $this->asTenant($club, fn () => Payment::sole()->amount));
    }
}
