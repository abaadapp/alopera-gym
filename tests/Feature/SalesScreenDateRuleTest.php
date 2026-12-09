<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Services\OrderService;
use App\Modules\Inventory\Services\PosService;
use App\Modules\Inventory\Services\StockService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * #200, the owner's decision (2026-12-09): one date for a sale everywhere — when it was completed. The sales screen
 * «عمليات البيع» and its export file a sale under the same date as تقرير المبيعات: a completed sale when it was completed
 * (a website order when it was handed over), a voided or cancelled one when it was voided or cancelled; an order still
 * waiting under the day it was placed (nothing has happened to it since). So for any period the screen's completed
 * total and count, and its cancelled count, are the report's.
 */
class SalesScreenDateRuleTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private Tenant $club;

    private User $owner;

    private Product $bar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->club();
        $this->owner = $this->owner($this->club);
        $this->actingAs($this->owner);
        $this->at('2026-10-01 09:00:00');
        $this->bar = $this->asTenant($this->club, function () {
            $product = Product::create(['name' => 'Protein bar', 'price' => 1.5, 'show_on_website' => true]);
            app(StockService::class)->move($product, 50, 'adjustment', null, 'opening', 0.8);

            return $product->fresh();
        });
    }

    private function at(string $muscat): void
    {
        $this->travelTo(CarbonImmutable::parse($muscat, 'Asia/Muscat'));
    }

    private function order(int $quantity = 1): Sale
    {
        return $this->asTenant($this->club, fn () => app(OrderService::class)->place([['product_id' => $this->bar->id, 'quantity' => $quantity]], ['name' => 'Salim', 'phone' => '96891234567'], 'pickup'));
    }

    private function till(int $quantity = 1): Sale
    {
        return $this->asTenant($this->club, fn () => app(PosService::class)->checkout([['product_id' => $this->bar->id, 'quantity' => $quantity]], 'cash'));
    }

    /** The screen's props for a custom period. */
    private function screen(string $from, string $to, array $query = []): array
    {
        return $this->get(route('club.sales.index', ['range' => 'custom', 'from' => $from, 'to' => $to] + $query))->assertOk()->viewData('page')['props'];
    }

    private function report(string $from, string $to): array
    {
        return $this->get(route('club.reports.show', ['report' => 'sales', 'from' => $from, 'to' => $to]))->assertOk()->viewData('page')['props']['data']['comparison'];
    }

    /** [completed total, completed count, cancelled count] as the screen and as the report give them. */
    private function both(string $from, string $to): array
    {
        $screen = $this->screen($from, $to)['totals'];
        $report = $this->report($from, $to);

        return [
            'screen' => [$screen['sold'], $screen['completed'], $screen['cancelled']],
            'report' => [$report['total']['current'], $report['count']['current'], $report['voided_count']['current']],
        ];
    }

    public function test_a_website_order_placed_in_one_month_and_handed_over_in_the_next_is_the_same_months_sale_on_the_screen_and_in_the_report(): void
    {
        $this->at('2026-10-15 10:00:00');
        $this->till(2); // 3.000, October
        $this->at('2026-10-31 20:00:00');
        $order = $this->order(4); // 6.000, placed in October
        $this->at('2026-11-02 10:00:00');
        $this->asTenant($this->club, fn () => app(OrderService::class)->deliver($order->fresh(), 'cash'));
        $this->at('2026-11-05 12:00:00');
        $this->till(1); // 1.500, November

        $october = $this->both('2026-10-01', '2026-10-31');
        $november = $this->both('2026-11-01', '2026-11-30');
        $this->assertSame(['3.000', 1, 0], $october['report']);
        $this->assertSame($october['report'], $october['screen'], 'October: the screen says what the report says');
        $this->assertSame(['7.500', 2, 0], $november['report']);
        $this->assertSame($november['report'], $november['screen'], 'November: the handed-over order is a November sale on both');

        // The rows: the order is listed in November, under the day it was handed over, with the day it was placed beside it.
        $rows = collect($this->screen('2026-11-01', '2026-11-30')['sales']['data']);
        $row = $rows->firstWhere('id', $order->id);
        $this->assertNotNull($row, 'listed in November');
        $this->assertSame('2026-11-02 10:00', $row['at']);
        $this->assertSame('2026-10-31 20:00', $row['ordered_at']);
        $this->assertNull($rows->firstWhere('number', '!=', $order->number)['ordered_at'], 'a till sale is completed when it is made: no second date');
        $this->assertNull(collect($this->screen('2026-10-01', '2026-10-31')['sales']['data'])->firstWhere('id', $order->id), 'not listed in October');

        // Sorted by that date: newest first, the till sale of the 5th above the order handed over on the 2nd.
        $this->assertSame([$order->id], collect($this->screen('2026-11-01', '2026-11-30', ['sort' => 'date', 'dir' => 'asc'])['sales']['data'])->take(1)->pluck('id')->all());

        // The export files the same rows under the same dates.
        $novemberCsv = $this->get(route('club.sales.export', ['format' => 'csv', 'range' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk()->streamedContent();
        $octoberCsv = $this->get(route('club.sales.export', ['format' => 'csv', 'range' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()->streamedContent();
        $this->assertStringContainsString($order->number, $novemberCsv);
        $this->assertStringContainsString('2026-11-02 10:00', $novemberCsv);
        $this->assertStringContainsString('تاريخ الطلب', $novemberCsv);
        $this->assertStringNotContainsString($order->number, $octoberCsv);
    }

    public function test_waiting_orders_are_listed_but_not_counted_and_cancellations_are_filed_when_they_happened(): void
    {
        $this->at('2026-10-30 18:00:00');
        $waiting = $this->order();
        $cancelled = $this->order(2);
        $this->at('2026-10-31 21:00:00');
        $voided = $this->till(2);
        $this->at('2026-11-03 11:00:00');
        $this->asTenant($this->club, fn () => app(OrderService::class)->cancel($cancelled->fresh(), 'لم يحضر للاستلام'));
        $this->asTenant($this->club, fn () => app(PosService::class)->void($voided->fresh(), 'مرتجع'));

        $october = $this->both('2026-10-01', '2026-10-31');
        $november = $this->both('2026-11-01', '2026-11-30');
        $this->assertSame(['0.000', 0, 0], $october['report']);
        $this->assertSame($october['report'], $october['screen']);
        $this->assertSame(['0.000', 0, 2], $november['report']);
        $this->assertSame($november['report'], $november['screen'], 'both cancellations are November\'s on the screen too');

        // The order still waiting is listed under the day it was placed, named apart, and summed nowhere.
        $screen = $this->screen('2026-10-01', '2026-10-31');
        $this->assertSame([$waiting->id], collect($screen['sales']['data'])->pluck('id')->all());
        $this->assertSame([1, 1], [$screen['totals']['count'], $screen['totals']['pending']]);
        $this->assertSame(
            [$cancelled->id, $voided->id],
            collect($this->screen('2026-11-01', '2026-11-30')['sales']['data'])->pluck('id')->sort()->values()->all(),
        );
    }
}
