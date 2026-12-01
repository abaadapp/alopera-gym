<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\Coupon;
use App\Modules\Gym\Models\LoyaltyEntry;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Services\CouponService;
use App\Modules\Gym\Services\LoyaltyService;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Inventory\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Loyalty points (owner's decision, 2026-12-01): earned once on an invoice paid in full, for the kinds the club chose;
 * turned into a discount code of the member's own; expiring oldest first; taken back with a voided invoice.
 */
class LoyaltyPointsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function loyaltyClub(array $over = []): Tenant
    {
        $club = $this->club();
        $this->actingAs($this->owner($club))->put(route('club.settings.loyalty.update'), $over + [
            'enabled' => true, 'points_per_omr' => 10, 'value_per_100' => '1.000', 'min_redeem' => 100, 'expiry_months' => 12, 'code_days' => 30,
            'earn_on' => ['membership' => true, 'pt' => true, 'program' => true, 'products' => true, 'other' => false],
        ])->assertSessionHasNoErrors();

        return $club;
    }

    private function paidMembership(Tenant $club, Member $member, string $price = '25'): Invoice
    {
        return $this->asTenant($club, function () use ($club, $member, $price) {
            $invoice = app(MembershipService::class)->sell($member, $this->plan($club, ['price' => $price]), ['invoice_message' => false])->invoice()->first();
            app(PaymentService::class)->record($invoice, $invoice->balance(), 'cash');

            return $invoice->fresh();
        });
    }

    public function test_a_paid_invoice_earns_once_and_the_points_become_her_own_code(): void
    {
        $club = $this->loyaltyClub();
        $member = $this->member($club);
        $invoice = $this->paidMembership($club, $member);
        $this->assertSame(250, $member->fresh()->loyalty_points); // 25 rials × 10
        $this->asTenant($club, fn () => app(LoyaltyService::class)->earn($invoice));
        $this->assertSame(250, $member->fresh()->loyalty_points, 'once per invoice');

        // An unpaid or other-kind sale earns nothing: a service line ("other") is off.
        $this->asTenant($club, function () use ($member) {
            $other = app(InvoiceService::class)->issue($member, [['description' => 'استشارة', 'unit_price' => 10]], ['type' => 'other']);
            app(PaymentService::class)->record($other, $other->balance(), 'cash');
        });
        $this->assertSame(250, $member->fresh()->loyalty_points);

        $this->post(route('club.members.loyalty.redeem', $member), ['points' => 50])->assertSessionHasErrors('points'); // under the minimum
        $this->post(route('club.members.loyalty.redeem', $member), ['points' => 200])->assertSessionHasNoErrors();
        $this->assertSame(50, $member->fresh()->loyalty_points);
        $coupon = $this->asTenant($club, fn () => Coupon::where('member_id', $member->id)->sole());
        $this->assertSame('2.000', $coupon->value);
        $this->assertSame(1, $coupon->max_uses);

        // Hers only.
        $other = $this->member($club);
        $plan = $this->plan($club, ['price' => 25]);
        $this->asTenant($club, function () use ($coupon, $other, $member, $plan) {
            DB::transaction(function () use ($coupon, $other) {
                try {
                    app(CouponService::class)->validate($coupon->code, $other, $this->plan(Tenant::find($coupon->tenant_id), ['price' => 25]), '25');
                    $this->fail('another member used her code');
                } catch (BusinessRuleException $e) {
                    $this->assertStringContainsString('خاص', $e->getMessage());
                }
            });
            DB::transaction(fn () => $this->assertSame($coupon->id, app(CouponService::class)->validate($coupon->code, $member, $plan, '25')->id));
        });

        $this->get(route('club.members.show', $member))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('loyalty.balance', 50)->where('loyalty.codes.0.code', $coupon->code)->has('loyalty.entries', 2));
    }

    public function test_points_expire_oldest_first_and_a_voided_invoice_takes_its_points_back(): void
    {
        $club = $this->loyaltyClub(['expiry_months' => 1]);
        $member = $this->member($club);
        $first = $this->paidMembership($club, $member, '10');   // 100
        $this->asTenant($club, fn () => LoyaltyEntry::where('invoice_id', $first->id)->update(['expires_on' => today()->subDay()]));
        $second = $this->asTenant($club, function () use ($member) {   // a product of 20: 200
            $product = Product::create(['name' => 'مكمل', 'price' => 20, 'is_active' => true, 'track_stock' => false]);
            $invoice = app(InvoiceService::class)->issue($member, [['description' => 'مكمل', 'unit_price' => 20, 'itemable' => $product]], ['type' => 'other']);
            app(PaymentService::class)->record($invoice, $invoice->balance(), 'cash');

            return $invoice->fresh();
        });
        $this->assertSame(300, $member->fresh()->loyalty_points);

        $this->asTenant($club, fn () => app(LoyaltyService::class)->expireDue(CarbonImmutable::today()));
        $this->assertSame(200, $member->fresh()->loyalty_points);

        $this->asTenant($club, fn () => app(LoyaltyService::class)->reverse($second));
        $this->assertSame(0, $member->fresh()->loyalty_points);
        $this->asTenant($club, fn () => $this->assertSame(['earn', 'earn', 'expire', 'reverse'], LoyaltyEntry::orderBy('id')->pluck('kind')->all()));
    }

    public function test_off_by_default_and_a_manual_adjustment_never_goes_below_zero(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $this->paidMembership($club, $member);
        $this->assertSame(0, $member->fresh()->loyalty_points, 'off until switched on');

        $this->actingAs($this->owner($club))->post(route('club.members.loyalty.adjust', $member), ['points' => 30, 'note' => 'هدية'])->assertSessionHasNoErrors();
        $this->post(route('club.members.loyalty.adjust', $member), ['points' => -31, 'note' => 'تصحيح'])->assertSessionHasErrors('points');
        $this->assertSame(30, $member->fresh()->loyalty_points);
    }
}
