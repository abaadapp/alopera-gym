<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Services\CreditNoteService;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Finance\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** A club that takes no cash (owner, 2026-12-26): «نقدًا» is not offered, and refused whichever way it is asked for. */
class NoCashClubTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function noCash(): Tenant
    {
        $club = $this->club();
        $club->forceFill(['settings' => array_merge($club->settings ?? [], ['takes_cash' => false])])->save();

        return $club;
    }

    private function invoice()
    {
        return app(InvoiceService::class)->issue(null, [['description' => 'بند', 'unit_price' => 10]], ['type' => 'other'], 'عميلة');
    }

    public function test_cash_is_refused_and_the_other_methods_stay_out_of_the_cash_box(): void
    {
        $club = $this->noCash();
        $owner = $this->owner($club);
        $invoice = $this->asTenant($club, fn () => $this->invoice());
        $this->assertStringNotContainsString('نقدًا', $this->actingAs($owner)->get(route('club.invoices.print', $invoice))->assertOk()->getContent());
        $this->actingAs($owner)->post(route('club.payments.store', $invoice), ['amount' => 10, 'method' => 'cash'])->assertSessionHasErrors('method');
        $this->assertSame(0, $this->asTenant($club, fn () => Payment::count()));

        $this->actingAs($owner)->post(route('club.payments.store', $invoice), ['amount' => 4, 'method' => 'other'])->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($invoice) {
            $this->assertSame('bank', Payment::sole()->account->kind);
            app(PaymentService::class)->record($invoice->fresh(), 6, 'card');
            $this->assertSame('paid', $invoice->fresh()->status);

            $box = app(ChartOfAccounts::class)->account('cash');
            $note = app(CreditNoteService::class)->issue($invoice->fresh(), 5, 'خصم');
            foreach ([['cash', null], ['other', $box->id]] as [$method, $account]) {
                try {
                    app(PaymentService::class)->refund($note, 5, $method, null, $account);
                    $this->fail('Money went out of a cash box the club does not have.');
                } catch (BusinessRuleException $e) {
                    $this->assertContains($e->rule, ['payment.no_cash', 'payment.account']);
                }
            }
            $this->assertSame(0, Payment::whereIn('account_id', Account::where('kind', 'cash')->select('id'))->count());
        });
    }

    public function test_the_screens_are_told_and_the_setting_turns_it_on_and_off(): void
    {
        $club = $this->noCash();
        $owner = $this->owner($club);
        $props = fn (string $name) => $this->actingAs($owner)->get(route($name))->assertOk()->viewData('page')['props'];
        $this->assertFalse($props('club.finance.summary')['tenant']['takes_cash']);
        $this->assertSame(['credit', 'card', 'bank_transfer'], $props('club.invoices.create')['methods']);
        $this->assertSame(['card', 'bank_transfer', 'other'], $props('club.gifts.index')['methods']);

        $settings = $props('club.settings.finance');
        $save = fn (array $more) => $this->actingAs($owner)->put(route('club.settings.finance.update'), ['receipt' => $settings['receipt'], 'spending' => $settings['spending']] + $more)->assertSessionHasNoErrors();
        $save([]);
        $this->assertFalse($club->fresh()->takesCash(), 'A save that does not name it leaves it.');
        $save(['takes_cash' => true]);
        $this->assertTrue($club->fresh()->takesCash());
        $save(['takes_cash' => false]);
        $this->assertFalse($club->fresh()->takesCash());
        $this->assertDatabaseHas('audit_logs', ['event' => 'settings.finance_updated']);
    }

    public function test_a_club_takes_cash_unless_it_says_otherwise(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            $invoice = $this->invoice();
            app(PaymentService::class)->record($invoice, 10, 'cash');
            $this->assertSame('cash', Payment::sole()->account->kind);
        });
    }
}
