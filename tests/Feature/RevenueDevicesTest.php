<?php

namespace Tests\Feature;

use App\Core\Auth\SystemRoles;
use App\Core\Support\BusinessRuleException;
use App\Models\Role;
use App\Models\Tenant;
use App\Modules\Accounting\Services\FinanceReports;
use App\Modules\Finance\Models\RevenueDevice;
use App\Modules\Finance\Models\RevenueDeviceDeposit as Deposit;
use App\Modules\Finance\Services\BankStatement;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Finance\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** «الأجهزة»: a bank statement read exactly or refused, each deposit checked once, and the desk never sent the account. */
class RevenueDevicesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** The bank's layout, with made-up numbers. */
    private const STATEMENT = "Sr No.\tDate Posted\tValue Date\tDescription\tDebit\tCredit\tBalance\n"
        ."1\t23-Dec-2026\t22-Dec-2026\tSama/1/3, 18, OWNER \nNAME,\n-200.000\t9,800.000\n"
        ."2\t23-Dec-2026\t23-Dec-2026\t111100000001, PS1, 888-\nRBS_BANK_ACCOUNT/20261223, \nMERCHANT PAYMENT,\n98.500\t9,898.500\n"
        ."3\t23-Dec-2026\t23-Dec-2026\tSama/9, 000000029468, \nTRUST ACCOUNT,\n28.554\t9,927.054\n"
        ."4\t24-Dec-2026\t24-Dec-2026\t111100000001, PS2, 888-\nRBS_BANK_ACCOUNT/20261224, \nMERCHANT PAYMENT,\n1,150.000\t11,077.054\n"
        ."5\t24-Dec-2026\t24-Dec-2026\t222200000004, PS3, 888-\nRBS_BANK_ACCOUNT/20261224, \nMERCHANT PAYMENT,\n1.966\t11,079.020\n"
        ."Account Transction History\nFrom Date :\t23-Dec-2026\tTo Date :\t24-Dec-2026\nGenerated on :\t24/12/2026 \n12:01:16 PM\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-26 12:00:00');
    }

    private function upload($user, string $text = self::STATEMENT)
    {
        $this->partialMock(BankStatement::class, fn ($mock) => $mock->shouldReceive('text')->andReturn($text));

        return $this->actingAs($user)->post(route('club.revenue-devices.statement'), ['file' => UploadedFile::fake()->createWithContent('s.pdf', "%PDF-1.4\n%%EOF")]);
    }

    private function devices(Tenant $club): array
    {
        return $this->asTenant($club, fn () => [
            RevenueDevice::create(['name' => 'الفيزا', 'kind' => 'terminal', 'merchant_account' => '111100000001']),
            RevenueDevice::create(['name' => 'الثلاجة', 'kind' => 'vending', 'merchant_account' => '222200000004']),
        ]);
    }

    private function cardPayment(Tenant $club, string $at, float $amount): void
    {
        $this->travelTo($at);
        $this->asTenant($club, function () use ($amount) {
            $invoice = app(InvoiceService::class)->issue(null, [['description' => 'اشتراك', 'unit_price' => $amount]], ['type' => 'membership'], 'مشتركة');
            app(PaymentService::class)->record($invoice, (string) $amount, 'card');
        });
        $this->travelTo('2026-12-26 12:00:00');
    }

    private function deposit(Tenant $club, string $amount): Deposit
    {
        return $this->asTenant($club, fn () => Deposit::where('amount', $amount)->sole());
    }

    private function balance(Tenant $club, string $key): string
    {
        return $this->asTenant($club, fn () => app(FinanceReports::class)->balanceIn($key));
    }

    public function test_a_statement_is_read_whole_or_refused(): void
    {
        $credits = app(BankStatement::class)->credits(self::STATEMENT);
        $this->assertSame(['98.500', '28.554', '1150.000', '1.966'], array_column($credits, 'amount'));
        $this->assertSame(['111100000001', null, '111100000001', '222200000004'], array_column($credits, 'merchant_account'));
        $this->assertSame('2026-12-24', $credits[3]['posted_on']);

        foreach ([str_replace('98.500', '99.500', self::STATEMENT), str_replace("1.966\t11,079.020", 'x', self::STATEMENT), 'not a statement'] as $broken) {
            try {
                app(BankStatement::class)->credits($broken);
                $this->fail('A statement that does not add up was taken.');
            } catch (BusinessRuleException $e) {
                $this->assertSame('file', $e->field);
            }
        }
    }

    public function test_the_same_statement_twice_adds_nothing_and_keeps_no_balance_or_outgoing_line(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->devices($club);
        $this->upload($owner)->assertSessionHasNoErrors();
        $this->upload($owner)->assertSessionHasNoErrors();
        $this->assertSame(4, $this->asTenant($club, fn () => Deposit::count()));
        $stored = $this->asTenant($club, fn () => Deposit::all()->toJson());
        $this->assertStringNotContainsString('OWNER', $stored);
        $this->assertStringNotContainsString('11079', $stored);
        $this->upload($owner, 'broken')->assertSessionHasErrors('file');
    }

    public function test_the_desk_sees_only_the_machines_amounts(): void
    {
        $club = $this->club();
        $this->devices($club);
        $this->upload($this->owner($club));
        $desk = $this->staff($club, 'reception');
        $response = $this->actingAs($desk)->get(route('club.revenue-devices.index'))->assertOk();
        $props = $response->viewData('page')['props'];
        $this->assertSame([3, [], []], [count($props['deposits']['data']), $props['unknown'], $props['devices']]);
        foreach (['28.554', 'TRUST', '111100000001', '9,898', '9898', 'PS1'] as $hidden) {
            $this->assertStringNotContainsString($hidden, json_encode($props['deposits']).json_encode($props['unknown']).json_encode($props['devices']));
        }
        $this->upload($desk)->assertForbidden();
        $this->actingAs($desk)->post(route('club.revenue-devices.store'), [])->assertForbidden();
        $this->actingAs($desk)->post(route('club.revenue-devices.reopen', $this->deposit($club, '1.966')))->assertForbidden();
        $this->actingAs($this->staff($club, 'trainer'))->get(route('club.revenue-devices.index'))->assertForbidden();
    }

    public function test_the_fridges_money_is_revenue_once_checked_and_can_be_undone(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->devices($club);
        $this->upload($owner);
        $fridge = $this->deposit($club, '1.966');
        $this->assertSame('0.000', $this->balance($club, 'revenue_devices'));
        $desk = $this->staff($club, 'reception');
        $check = fn () => $this->actingAs($desk)->post(route('club.revenue-devices.check', $fridge), ['correct' => true]);
        $check()->assertSessionHasNoErrors();
        $check()->assertSessionHasErrors(); // twice is once
        $this->assertSame(['1.966', '1.966'], [$this->balance($club, 'revenue_devices'), $this->balance($club, 'bank')]);

        $revenue = $this->actingAs($owner)->get(route('club.finance.revenue'))->viewData('page')['props'];
        $this->assertSame(['1.966', 'الثلاجة', 'device'], [$revenue['total'], $revenue['rows']['data'][0]['customer'], $revenue['rows']['data'][0]['paid_by']]);

        $this->actingAs($owner)->post(route('club.revenue-devices.reopen', $fridge))->assertSessionHasNoErrors();
        $this->assertSame(['0.000', '0.000'], [$this->balance($club, 'revenue_devices'), $this->balance($club, 'bank')]);
        $check()->assertSessionHasNoErrors();
        $this->assertSame('1.966', $this->balance($club, 'revenue_devices'));
    }

    public function test_the_terminal_settles_the_card_payments_and_adds_no_revenue(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->cardPayment($club, '2026-12-22 15:00:00', 100);
        $this->cardPayment($club, '2026-12-23 23:30:00', 1200);
        $this->devices($club);
        $this->upload($owner);
        $desk = $this->staff($club, 'reception');

        $rows = collect($this->actingAs($desk)->get(route('club.revenue-devices.index'))->viewData('page')['props']['deposits']['data'])->keyBy('amount');
        $this->assertSame(['100.000', '1.500', true], [$rows['98.500']['compare']['recorded'], $rows['98.500']['compare']['difference'], $rows['98.500']['compare']['matched']]);
        $this->assertFalse($rows['1150.000']['compare']['matched'], '50 of 1200 is more than a bank fee.');
        $this->assertNull($rows['1.966']['compare']);

        $this->actingAs($desk)->post(route('club.revenue-devices.check', $this->deposit($club, '98.500')), ['correct' => true])->assertSessionHasNoErrors();
        $this->assertSame(['1200.000', '98.500', '1.500', '1300.000'], [$this->balance($club, 'card_clearing'), $this->balance($club, 'bank'), $this->balance($club, 'bank_fees'), $this->balance($club, 'revenue_membership')]);
        $this->assertSame('0.000', $this->balance($club, 'revenue_devices'));

        $big = $this->deposit($club, '1150.000');
        $this->actingAs($desk)->post(route('club.revenue-devices.check', $big), ['correct' => true])->assertSessionHasErrors();
        $this->actingAs($desk)->post(route('club.revenue-devices.check', $big), ['correct' => false])->assertSessionHasErrors('note');
        $this->actingAs($desk)->post(route('club.revenue-devices.check', $big), ['correct' => false, 'note' => 'ناقص 50'])->assertSessionHasNoErrors();
        $this->assertSame(['disputed', 'ناقص 50'], [$big->fresh()->status, $big->fresh()->note]);
        $this->actingAs($owner)->post(route('club.revenue-devices.check', $big), ['correct' => true])->assertSessionHasNoErrors();
        $this->assertSame(['50.000', '1248.500', '1.500'], [$this->balance($club, 'card_clearing'), $this->balance($club, 'bank'), $this->balance($club, 'bank_fees')]);
    }

    public function test_a_new_machine_takes_its_waiting_deposits_and_other_money_is_set_aside(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->upload($owner);
        $add = fn (array $data) => $this->actingAs($owner)->post(route('club.revenue-devices.store'), $data);
        $add(['name' => 'القهوة', 'kind' => 'vending', 'merchant_account' => '222200000004'])->assertSessionHasNoErrors();
        $this->assertSame('القهوة', $this->asTenant($club, fn () => $this->deposit($club, '1.966')->device->name));
        $add(['name' => 'مكرر', 'kind' => 'vending', 'merchant_account' => '222200000004'])->assertSessionHasErrors('merchant_account');
        $add(['name' => 'الفيزا', 'kind' => 'terminal', 'merchant_account' => '111100000001'])->assertSessionHasNoErrors();
        $add(['name' => 'فيزا ثانية', 'kind' => 'terminal', 'merchant_account' => '333300000001'])->assertSessionHasErrors('kind');

        $other = $this->deposit($club, '28.554');
        $this->actingAs($owner)->post(route('club.revenue-devices.ignore', $other))->assertSessionHasNoErrors();
        $this->assertSame([], $this->actingAs($owner)->get(route('club.revenue-devices.index'))->viewData('page')['props']['unknown']);
        $this->assertSame('0.000', $this->balance($club, 'bank'));

        // Another club's machines and deposits are out of reach.
        $stranger = $this->owner($this->club('Other'));
        $this->actingAs($stranger)->post(route('club.revenue-devices.check', $this->deposit($club, '1.966')), ['correct' => true])->assertNotFound();
    }

    public function test_checking_is_the_desks_and_the_statement_the_owners(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            $of = fn (string $key) => Role::where('key', $key)->firstOrFail()->permissions;
            $this->assertContains('revenue_devices.check', $of(SystemRoles::RECEPTION));
            $this->assertContains('revenue_devices.check', $of(SystemRoles::MANAGER));
            $this->assertNotContains('revenue_devices.manage', $of(SystemRoles::MANAGER));
            $this->assertNotContains('revenue_devices.check', $of(SystemRoles::TRAINER));
        });
    }
}
