<?php

namespace Tests\Feature;

use App\Modules\Finance\Services\CreditNoteService;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Services\GiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** «الإيرادات»: every revenue with where it came from, adding up to the summary's revenue whatever happened to its invoice. */
class RevenuePageTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function invoice(string $name, float $price, string $type = 'other', array $line = [])
    {
        return app(InvoiceService::class)->issue(null, [['description' => "بند {$name}", 'unit_price' => $price] + $line], ['type' => $type], $name);
    }

    private function props($user, array $query = []): array
    {
        return $this->actingAs($user)->get(route('club.finance.revenue', $query))->assertOk()->viewData('page')['props'];
    }

    public function test_each_revenue_says_where_it_came_from_and_all_add_up_to_the_summary(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->asTenant($club, function () {
            $pay = app(PaymentService::class);
            $card = $this->invoice('سارة', 25, 'membership');
            $pay->record($card, '25', 'card');
            $this->invoice('غرامة', 100);
            $part = $this->invoice('هند', 40);
            $pay->record($part, '10', 'cash');
            $both = $this->invoice('منى', 30, 'pt');
            $pay->record($both, '10', 'cash');
            $pay->record($both->fresh(), '20', 'card');
            app(InvoiceService::class)->void($this->invoice('خطأ', 7), 'أُصدرت بالخطأ');
            app(CreditNoteService::class)->issue($card->fresh(), '5', 'خصم');
        });

        $p = $this->props($owner);
        $summary = $this->actingAs($owner)->get(route('club.finance.summary'))->viewData('page')['props']['summary'];
        $this->assertSame('190.000', $p['total']); // 25 + 100 + 40 + 30 + 7 − 7 − 5
        $this->assertSame($summary['revenue'], $p['total']);
        $this->assertNull($p['filteredTotal']);
        $sum = fn (array $list) => number_format(array_sum(array_column($list, 'amount')), 3, '.', '');
        $this->assertSame(['190.000', '190.000', '190.000'], [$sum($p['types']), $sum($p['payments']), $sum($p['rows']['data'])]);
        $this->assertEquals(['card' => '20.000', 'mixed' => '30.000', 'partial' => '40.000', 'unpaid' => '100.000', 'void' => '0.000'], array_column($p['payments'], 'amount', 'key'));

        $sara = collect($p['rows']['data'])->firstWhere(fn ($r) => $r['customer'] === 'سارة' && $r['amount'] === '25.000');
        $this->assertSame(['بند سارة'], $sara['items']);
        $this->assertSame('بطاقة (جهاز الشبكة)', $sara['paid_by_label']);
        $this->assertCount(1, $sara['receipts']);

        $this->assertSame(['بطاقة (جهاز الشبكة)', 'نقدًا'], collect($p['rows']['data'])->firstWhere('customer', 'منى')['methods']);

        $unpaid = $this->props($owner, ['paid_by' => 'unpaid']);
        $this->assertSame(['100.000', 1, 'غرامة'], [$unpaid['filteredTotal'], $unpaid['rows']['total'], $unpaid['rows']['data'][0]['customer']]);
        $this->assertSame('190.000', $unpaid['total'], 'The total stays the period\'s whatever is filtered.');
        $this->assertSame('30.000', $this->props($owner, ['q' => 'منى'])['filteredTotal']);
        $pt = collect($p['types'])->firstWhere('amount', '30.000');
        $this->assertSame('30.000', $this->props($owner, ['account_id' => $pt['id']])['filteredTotal']);
        $this->assertSame('0.000', $this->props($owner, ['from' => '2020-01-01', 'to' => '2020-01-31'])['total']);
    }

    public function test_a_gift_is_revenue_when_it_is_used_and_names_who_paid_for_it(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $plan = $this->plan($club, ['price' => 30]);
        $gift = $this->asTenant($club, function () use ($plan) {
            $gift = app(GiftService::class)->issue($plan, ['giver_name' => 'Sara', 'giver_phone' => '96891234567', 'recipient_name' => 'Noor', 'recipient_phone' => '91234567'], 'staff');
            app(PaymentService::class)->record($gift->invoice, $gift->invoice->balance(), 'card');

            return $gift->fresh();
        });
        $before = $this->props($owner);
        $this->assertSame(['0.000', '30.000'], [$before['total'], $before['giftsOwed']]);

        $member = $this->member($club, ['phone' => '91234567']);
        $this->asTenant($club, fn () => app(GiftService::class)->redeem($gift, $member, today()->toDateString(), 'staff'));
        $after = $this->props($owner);
        $this->assertSame(['30.000', '0.000'], [$after['total'], $after['giftsOwed']]);
        $this->assertSame(['Sara', 'card'], [$after['rows']['data'][0]['customer'], $after['rows']['data'][0]['paid_by']]);
    }

    public function test_credit_moved_from_another_invoice_counts_as_its_own_payment_method(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $member = $this->member($club);
        $this->asTenant($club, function () use ($member) {
            $issue = fn (float $price) => app(InvoiceService::class)->issue($member, [['description' => 'اشتراك', 'unit_price' => $price]], ['type' => 'membership']);
            $first = $issue(20);
            $payment = app(PaymentService::class)->record($first, '20', 'card');
            // Held money, as an online payment that arrives late is: all of it credit, then applied to the second.
            $payment->forceFill(['credit_amount' => '20.000'])->save();
            $second = $issue(20);
            $payment->allocations()->create(['invoice_id' => $second->id, 'amount' => '20.000']);
            $second->forceFill(['paid_total' => '20.000', 'status' => 'paid'])->save();
            $first->forceFill(['paid_total' => '0.000', 'status' => 'issued'])->save();
        });
        $this->assertEquals(['card' => '20.000', 'unpaid' => '20.000'], array_column($this->props($owner)['payments'], 'amount', 'key'));
    }

    public function test_only_who_sees_the_clubs_books_opens_it_and_sees_only_her_club(): void
    {
        $club = $this->club();
        $other = $this->club('Other');
        $this->asTenant($other, fn () => $this->invoice('غريبة', 50));
        $this->actingAs($this->staff($club, 'reception'))->get(route('club.finance.revenue'))->assertForbidden();
        $this->assertSame(['0.000', 0], [($p = $this->props($this->owner($club)))['total'], $p['rows']['total']]);
    }
}
