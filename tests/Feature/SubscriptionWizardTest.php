<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Models\Coupon;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «اشتراك جديد» (owner's decision, 2026-12-08): a subscriber — picked, or registered with the sale — a plan and the
 * whole payment, in one step. Sold only paid, and all or nothing: a refused sale leaves no member, no membership, no
 * invoice and no payment.
 */
class SubscriptionWizardTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** @return array<string, mixed> a new subscriber paying by card for this plan (no cash on this screen, 2026-12-10), her health answered */
    private function newSubscriber(MembershipPlan $plan, array $overrides = []): array
    {
        return $overrides + [
            'full_name' => 'سارة الهنائية', 'phone' => '9123 4567', 'email' => 'Sara@Example.com', 'gender' => 'female',
            'membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'card', 'payment_reference' => 'POS-1',
        ] + $this->healthForm();
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} members, memberships, invoices, payments */
    private function counts(Tenant $club): array
    {
        return $this->asTenant($club, fn () => [Member::count(), Membership::count(), Invoice::count(), Payment::count()]);
    }

    public function test_a_new_subscriber_paying_by_card_is_registered_sold_paid_and_active(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club, ['price' => 25, 'signup_fee' => 5]);
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->get(route('club.subscriptions.create'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Gym/Subscriptions/Create')->where('plans.0.id', $plan->id)->where('done', null));

        $response = $this->actingAs($reception)->post(route('club.subscriptions.store'), $this->newSubscriber($plan))->assertSessionHasNoErrors();

        [$member, $membership] = $this->asTenant($club, fn () => [Member::sole(), Membership::sole()]);
        $response->assertRedirect(route('club.subscriptions.create', ['done' => $membership->id]));
        $this->assertSame(['96891234567', 'sara@example.com', 'female'], [$member->phone, $member->email, $member->gender]);
        $this->asTenant($club, function () use ($member, $membership) {
            $this->assertSame($member->id, $membership->member_id);
            $this->assertSame(Membership::SCHEDULED, $membership->status);
            $this->assertSame(Membership::KIND_NEW, $membership->kind);
            // A first membership carries its signup fee.
            $this->assertSame('30.000', $membership->total);
            $this->assertSame(Invoice::PAID, Invoice::sole()->status);
            $this->assertSame(['30.000', 'card', Payment::COMPLETED], [Payment::sole()->amount, Payment::sole()->method, Payment::sole()->status]);
        });

        // The last step shows the sale made: the membership, her, the invoice and the receipt.
        $this->actingAs($reception)->get(route('club.subscriptions.create', ['done' => $membership->id]))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('done.membership.status', Membership::SCHEDULED)
                ->where('done.member.id', $member->id)->where('done.member.enrolled', false)
                ->where('done.invoice.id', $membership->invoice_id)->where('done.invoice.reachable', true)
                ->where('done.payment.amount', '30.000'));
    }

    public function test_an_existing_subscriber_renews_after_her_current_period(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club, ['price' => 25, 'signup_fee' => 5]);
        $member = $this->member($club);
        $current = $this->activeMembership($club, $member, $plan);

        $this->actingAs($this->owner($club))->post(route('club.subscriptions.store'), [
            'member_id' => $member->id, 'membership_plan_id' => $plan->id, 'mode' => 'renewal', 'payment_method' => 'card', 'payment_reference' => 'POS-77',
            // Ignored for an existing subscriber: she is not registered again.
            'full_name' => 'اسم آخر', 'phone' => '91112222',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->asTenant($club, function () use ($member, $current) {
            $this->assertSame(1, Member::count());
            $this->assertNotSame('اسم آخر', $member->fresh()->full_name);
            $renewal = Membership::whereKeyNot($current->id)->sole();
            $this->assertSame(Membership::KIND_RENEWAL, $renewal->kind);
            $this->assertSame($current->ends_on->addDay()->toDateString(), $renewal->starts_on->toDateString());
            $this->assertSame(Membership::SCHEDULED, $renewal->status);
            // Not her first: no signup fee.
            $this->assertSame('25.000', $renewal->total);
            $this->assertSame(Invoice::PAID, $renewal->invoice->status);
            $this->assertSame('POS-77', Payment::where('invoice_id', $renewal->invoice_id)->sole()->reference);
        });
    }

    /** A card sale asks no terminal number (owner's decision, 2026-12-22): it is sold and paid without one. */
    public function test_a_card_without_a_reference_is_sold_and_paid(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club);

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['payment_method' => 'card', 'payment_reference' => '']))
            ->assertSessionHasNoErrors();
        $this->asTenant($club, function () {
            $this->assertSame(Invoice::PAID, Invoice::sole()->status);
            $payment = Payment::sole();
            $this->assertSame('card', $payment->method);
            $this->assertNull($payment->reference);
        });
    }

    public function test_a_refusal_after_the_subscriber_is_registered_undoes_the_registration_too(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club);
        $this->asTenant($club, fn () => Coupon::create(['code' => 'OTHERPLAN', 'type' => 'percent', 'value' => 10, 'plan_ids' => [$plan->id + 999]]));
        $reception = $this->staff($club, 'reception');

        // An invalid coupon is refused by the sale, after the member was made in the same transaction.
        $this->actingAs($reception)->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['coupon_code' => 'otherplan']))
            ->assertSessionHasErrors('coupon_code');
        $this->assertSame([0, 0, 0, 0], $this->counts($club));

        // A transfer from who may not confirm transfers is refused by the payment, after the invoice was issued.
        $this->actingAs($reception)->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['payment_method' => 'bank_transfer']))
            ->assertSessionHasErrors('method');
        $this->assertSame([0, 0, 0, 0], $this->counts($club));
    }

    public function test_a_phone_already_registered_is_refused_and_nothing_is_created(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club);
        $this->member($club, ['full_name' => 'مسجّلة', 'phone' => '96891234567']);

        // Typed differently, the same number once normalized.
        $this->actingAs($this->owner($club))->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['phone' => '+968 9123 4567']))
            ->assertSessionHasErrors('phone');
        $this->assertSame([1, 0, 0, 0], $this->counts($club));
    }

    public function test_without_memberships_sell_the_page_and_the_sale_are_forbidden(): void
    {
        $club = $this->club();
        $plan = $this->plan($club);
        $member = $this->member($club);
        $trainer = $this->staff($club, 'trainer');

        $this->actingAs($trainer)->get(route('club.subscriptions.create'))->assertForbidden();
        $this->actingAs($trainer)->post(route('club.subscriptions.store'), $this->newSubscriber($plan))->assertForbidden();
        $this->actingAs($trainer)->post(route('club.subscriptions.store'), ['member_id' => $member->id, 'membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'card', 'payment_reference' => 'POS-2'])
            ->assertForbidden();
        $this->assertSame([1, 0, 0, 0], $this->counts($club));
    }

    public function test_who_may_only_view_members_sells_to_a_registered_one_but_registers_no_one(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club);
        $member = $this->member($club);
        // The point-of-sale cashier: memberships.sell and members.view, not members.manage.
        $cashier = $this->staff($club, 'cashier');

        $this->actingAs($cashier)->get(route('club.subscriptions.create'))->assertOk();
        $this->actingAs($cashier)->post(route('club.subscriptions.store'), $this->newSubscriber($plan))->assertForbidden();
        $this->assertSame([1, 0, 0, 0], $this->counts($club));

        $this->actingAs($cashier)->post(route('club.subscriptions.store'), ['member_id' => $member->id, 'membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'card', 'payment_reference' => 'POS-2'])
            ->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame(Membership::ACTIVE, Membership::sole()->status));
    }

    public function test_a_manual_discount_needs_plans_manage(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club, ['price' => 25]);

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['discount' => 5]))
            ->assertSessionHasErrors('discount');
        $this->assertSame([0, 0, 0, 0], $this->counts($club));

        $this->actingAs($this->owner($club))->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['discount' => 5]))->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame(['5.000', '20.000'], [Membership::sole()->discount, Payment::sole()->amount]));
    }

    public function test_the_same_form_sent_twice_sells_once(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club);
        $owner = $this->owner($club);
        $form = $this->newSubscriber($plan, ['client_key' => 'wizard-key-1']);

        $first = $this->actingAs($owner)->post(route('club.subscriptions.store'), $form)->assertSessionHasNoErrors();
        $second = $this->actingAs($owner)->post(route('club.subscriptions.store'), $form)->assertSessionHasNoErrors();

        $this->assertSame([1, 1, 1, 1], $this->counts($club));
        $this->assertSame($first->headers->get('Location'), $second->headers->get('Location'));
    }

    public function test_the_sale_and_the_new_subscriber_belong_to_the_branch_where_it_happens(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club);
        [$khoud, $salalah] = $this->asTenant($club, fn () => [Branch::create(['name' => 'فرع الخوض', 'is_active' => true]), Branch::create(['name' => 'فرع صلالة', 'is_active' => true])]);

        // A desk tied to a branch: hers, whatever the form says.
        $reception = $this->staff($club, 'reception', ['branch_id' => $khoud->id]);
        $this->actingAs($reception)->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['branch_id' => $salalah->id]))->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($khoud) {
            $this->assertSame($khoud->id, (int) Member::sole()->branch_id);
            $this->assertSame($khoud->id, (int) Membership::sole()->branch_id);
            $this->assertSame($khoud->id, (int) Invoice::sole()->branch_id);
        });

        // A club-wide user: the branch the top bar shows; an existing subscriber stays in her own branch.
        $owner = $this->owner($club);
        $member = $this->asTenant($club, fn () => Member::sole());
        $this->actingAs($owner)->post(route('club.branch.switch'), ['branch_id' => $salalah->id]);
        $this->actingAs($owner)->post(route('club.subscriptions.store'), ['member_id' => $member->id, 'membership_plan_id' => $plan->id, 'mode' => 'renewal', 'payment_method' => 'card', 'payment_reference' => 'POS-2'])
            ->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($khoud, $salalah, $member) {
            $renewal = Membership::latest('id')->first();
            $this->assertSame($salalah->id, (int) $renewal->branch_id);
            $this->assertSame($salalah->id, (int) $renewal->invoice->branch_id);
            $this->assertSame($khoud->id, (int) $member->fresh()->branch_id);
        });
    }

    public function test_a_quote_without_a_member_prices_a_first_membership(): void
    {
        $club = $this->club();
        $plan = $this->plan($club, ['price' => 25, 'signup_fee' => 5]);
        $member = $this->member($club);
        $this->asTenant($club, function () use ($plan) {
            Coupon::create(['code' => 'TEN', 'type' => 'percent', 'value' => 10, 'plan_ids' => [$plan->id], 'per_member_limit' => 1]);
            Coupon::create(['code' => 'HERS', 'type' => 'percent', 'value' => 10, 'member_id' => Member::sole()->id]);
        });
        $owner = $this->owner($club);

        $this->actingAs($owner)->getJson(route('club.memberships.quote', ['membership_plan_id' => $plan->id]))->assertOk()
            ->assertJson(['price' => '25.000', 'signup_fee' => '5.000', 'discount' => '0.000', 'total' => '30.000', 'coupon_error' => null, 'discount_error' => null]);
        $this->actingAs($owner)->getJson(route('club.memberships.quote', ['membership_plan_id' => $plan->id, 'coupon_code' => 'ten']))->assertOk()
            ->assertJson(['discount' => '2.500', 'total' => '27.500', 'coupon_error' => null]);
        // A coupon of another member is not hers.
        $this->actingAs($owner)->getJson(route('club.memberships.quote', ['membership_plan_id' => $plan->id, 'coupon_code' => 'HERS']))->assertOk()
            ->assertJson(['discount' => '0.000', 'coupon_error' => 'هذا الكود خاص بمشتركة أخرى.']);
        // A start date and a manual discount, as the sale will make them.
        $end = $this->asTenant($club, fn () => $plan->endDateFrom(today()->addDays(3)->toImmutable())->toDateString());
        $this->actingAs($owner)->getJson(route('club.memberships.quote', ['membership_plan_id' => $plan->id, 'discount' => 4, 'starts_on' => today()->addDays(3)->toDateString()]))
            ->assertJson(['discount' => '4.000', 'total' => '26.000', 'ends_on' => $end]);
        $this->actingAs($owner)->getJson(route('club.memberships.quote', ['membership_plan_id' => $plan->id, 'discount' => 40]))
            ->assertJson(['discount_error' => 'الخصم أكبر من سعر الباقة.']);
        // Who may not give a discount gets none in the price either.
        $this->actingAs($this->staff($club, 'reception'))->getJson(route('club.memberships.quote', ['membership_plan_id' => $plan->id, 'discount' => 4]))
            ->assertJson(['discount' => '0.000', 'total' => '30.000']);

        // With a member, as before: her first membership carries the fee, her next one does not.
        $this->actingAs($owner)->getJson(route('club.memberships.quote', ['member_id' => $member->id, 'membership_plan_id' => $plan->id]))->assertJson(['signup_fee' => '5.000']);
        $this->fundAccounts($club);
        $this->activeMembership($club, $member, $plan);
        $this->actingAs($owner)->getJson(route('club.memberships.quote', ['member_id' => $member->id, 'membership_plan_id' => $plan->id]))->assertJson(['signup_fee' => '0.000', 'total' => '25.000']);
    }

    public function test_the_member_search_says_who_has_had_a_membership(): void
    {
        $club = $this->club();
        $plan = $this->plan($club);
        $this->fundAccounts($club);
        $returning = $this->member($club, ['full_name' => 'Returning One']);
        $this->activeMembership($club, $returning, $plan);
        $this->member($club, ['full_name' => 'Fresh One']);

        $hits = collect($this->actingAs($this->owner($club))->getJson(route('club.members.search', ['q' => 'One']))->assertOk()->json())->keyBy('full_name');
        $this->assertTrue($hits['Returning One']['has_memberships']);
        $this->assertFalse($hits['Fresh One']['has_memberships']);
    }
}
