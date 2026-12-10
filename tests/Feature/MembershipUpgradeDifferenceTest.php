<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Gym\Services\PaidSales;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «الانتقال لباقة أعلى» (owner's choice, 2026-12-10): she pays the higher plan's price less what her current plan is
 * worth, from the same start day. Only up: never cheaper, never shorter; not while frozen.
 */
class MembershipUpgradeDifferenceTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Muscat'));
    }

    private function months(Tenant $club, int $months, int $price, string $name): MembershipPlan
    {
        return $this->plan($club, ['name' => $name, 'duration_value' => $months, 'duration_unit' => 'month', 'price' => $price]);
    }

    private function sold(Tenant $club, MembershipPlan $plan, array $options = []): Membership
    {
        $member = $this->member($club);

        return $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $plan, 'new', $options, ['method' => 'cash']));
    }

    private function up(Tenant $club, Membership $current, MembershipPlan $plan): Membership
    {
        return $this->asTenant($club, fn () => app(PaidSales::class)->upgrade(Membership::findOrFail($current->id), $plan, [], ['method' => 'cash']));
    }

    public function test_moving_up_charges_the_price_difference_and_keeps_the_start(): void
    {
        $club = $this->club();
        $monthly = $this->months($club, 1, 15, 'شهرية');
        $quarterly = $this->months($club, 3, 40, 'ثلاثية');
        $current = $this->sold($club, $monthly, ['starts_on' => '2026-12-04']);

        $new = $this->up($club, $current, $quarterly);

        $this->asTenant($club, function () use ($new, $current, $quarterly) {
            $this->assertSame('25.000', $new->invoice->total);
            $this->assertSame(['2026-12-04', $quarterly->endDateFrom(CarbonImmutable::parse('2026-12-04'))->toDateString()], [$new->starts_on->toDateString(), $new->ends_on->toDateString()]);
            $this->assertSame(Membership::ACTIVE, $new->status);
            $this->assertSame(Membership::CANCELLED, Membership::findOrFail($current->id)->status);
        });
    }

    public function test_a_chain_of_upgrades_charges_only_the_new_difference(): void
    {
        $club = $this->club();
        $a = $this->months($club, 1, 100, 'A');
        $b = $this->months($club, 2, 150, 'B');
        $c = $this->months($club, 3, 200, 'C');

        $second = $this->up($club, $this->sold($club, $a), $b);
        $third = $this->up($club, $second, $c);

        $this->asTenant($club, fn () => $this->assertSame(['50.000', '50.000'], [$second->invoice->total, $third->invoice->total]));
    }

    public function test_a_cheaper_equal_or_shorter_plan_is_refused(): void
    {
        $club = $this->club();
        $current = $this->sold($club, $this->months($club, 3, 40, 'ثلاثية'));

        foreach ([$this->months($club, 6, 40, 'نفس السعر'), $this->months($club, 6, 30, 'أرخص'), $this->months($club, 2, 50, 'أقصر وأغلى')] as $plan) {
            try {
                $this->up($club, $current, $plan);
                $this->fail('moved to '.$plan->name);
            } catch (BusinessRuleException $e) {
                $this->assertContains($e->rule, ['membership.upgrade_not_higher', 'membership.upgrade_shorter']);
            }
        }
        $this->asTenant($club, fn () => $this->assertSame(Membership::ACTIVE, Membership::findOrFail($current->id)->status));
    }

    public function test_a_frozen_membership_cannot_move_up_until_resumed(): void
    {
        $club = $this->club();
        $current = $this->sold($club, $this->months($club, 1, 15, 'شهرية'));
        $quarterly = $this->months($club, 3, 40, 'ثلاثية');
        $this->asTenant($club, fn () => app(MembershipService::class)->freeze(Membership::findOrFail($current->id), 5, 'سفر'));

        $this->expectException(BusinessRuleException::class);
        $this->up($club, $current, $quarterly);
    }

    public function test_frozen_days_already_taken_stay_added_and_count_against_the_new_plan(): void
    {
        $club = $this->club();
        $current = $this->sold($club, $this->months($club, 1, 15, 'شهرية'), ['starts_on' => '2026-12-04']);
        $quarterly = $this->months($club, 3, 40, 'ثلاثية');
        $this->asTenant($club, function () use ($current) {
            app(MembershipService::class)->freeze(Membership::findOrFail($current->id), 3, 'سفر', CarbonImmutable::parse('2026-12-05'));
            app(MembershipService::class)->resume(Membership::findOrFail($current->id), CarbonImmutable::parse('2026-12-08'));
        });

        $new = $this->up($club, $current, $quarterly);

        $this->asTenant($club, function () use ($new, $quarterly) {
            $this->assertSame($quarterly->endDateFrom(CarbonImmutable::parse('2026-12-04'))->addDays(3)->toDateString(), $new->ends_on->toDateString());
            $this->assertSame([3, 1], [$new->freeze_days_used, $new->freezes_count]);
        });
    }

    public function test_a_waiting_membership_moves_up_and_still_waits(): void
    {
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $monthly = $this->months($club, 1, 15, 'شهرية');
        $quarterly = $this->months($club, 3, 40, 'ثلاثية');
        $current = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $monthly, 'new', [], ['method' => 'cash']));

        $new = $this->up($club, $current, $quarterly);

        $this->asTenant($club, fn () => $this->assertTrue(Membership::findOrFail($new->id)->isWaiting()));
    }

    public function test_a_move_up_keeps_the_sessions_already_used(): void
    {
        $club = $this->club();
        $current = $this->sold($club, $this->plan($club, ['name' => '12 حصة', 'price' => 30, 'sessions_limit' => 12]));
        $this->asTenant($club, fn () => Membership::whereKey($current->id)->update(['sessions_used' => 11]));
        $more = $this->plan($club, ['name' => '16 حصة', 'price' => 40, 'sessions_limit' => 16]);

        $new = $this->up($club, $current, $more);

        $this->asTenant($club, fn () => $this->assertSame([11, 16], [Membership::findOrFail($new->id)->sessions_used, Membership::findOrFail($new->id)->sessions_total]));
    }

    public function test_a_long_waiting_membership_moves_up_to_a_plan_of_the_same_length(): void
    {
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $monthly = $this->months($club, 1, 15, 'شهرية');
        $this->travelTo(CarbonImmutable::parse('2026-10-01 10:00', 'Asia/Muscat'));
        $current = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $monthly, 'new', [], ['method' => 'cash']));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Muscat'));

        $new = $this->up($club, $current, $this->months($club, 1, 25, 'شهرية مع الحصص'));

        $this->asTenant($club, fn () => $this->assertTrue(Membership::findOrFail($new->id)->isWaiting()));
    }

    public function test_the_quote_shows_the_same_difference(): void
    {
        $club = $this->club();
        $monthly = $this->months($club, 1, 15, 'شهرية');
        $quarterly = $this->months($club, 3, 40, 'ثلاثية');
        $current = $this->sold($club, $monthly, ['starts_on' => '2026-12-04']);

        $this->actingAs($this->owner($club))->getJson(route('club.memberships.quote', ['member_id' => $current->member_id, 'membership_plan_id' => $quarterly->id, 'upgrade_from' => $current->id]))
            ->assertOk()->assertJson(['credit' => '15.000', 'total' => '25.000', 'ends_on' => $quarterly->endDateFrom(CarbonImmutable::parse('2026-12-04'))->toDateString()]);
    }
}
