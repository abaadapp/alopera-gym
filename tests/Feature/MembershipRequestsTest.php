<?php

namespace Tests\Feature;

use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\MembershipRequest;
use App\Modules\Gym\Services\PaidSales;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Approval requests (2026-12-10): who lacks the permission sends the whole change; an approved move up is collected at
 * the desk exactly as approved, a new start date is done on approval. Everything is checked again at each step.
 */
class MembershipRequestsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Muscat'));
    }

    /** @return array{0: Membership, 1: MembershipPlan} a monthly at 15 sold on 4 December, and a quarterly at 40 */
    private function sale(Tenant $club): array
    {
        $monthly = $this->plan($club, ['name' => 'شهرية', 'price' => 15]);
        $quarterly = $this->plan($club, ['name' => 'ثلاثية', 'price' => 40, 'duration_value' => 3]);
        $member = $this->member($club);
        $current = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $monthly, 'new', ['starts_on' => '2026-12-04'], ['method' => 'cash']));

        return [$current, $quarterly];
    }

    private function askUpgrade($user, Membership $m, MembershipPlan $plan)
    {
        return $this->actingAs($user)->post(route('club.membership-requests.store', $m), ['type' => 'upgrade', 'membership_plan_id' => $plan->id, 'reason' => 'تريد الحصص أيضًا']);
    }

    private function last(Tenant $club): MembershipRequest
    {
        return $this->asTenant($club, fn () => MembershipRequest::latest('id')->firstOrFail());
    }

    private function collect($user, MembershipRequest $r, string $key)
    {
        return $this->actingAs($user)->post(route('club.membership-requests.collect', $r), ['payment_method' => 'cash', 'client_key' => $key]);
    }

    public function test_reception_sends_an_upgrade_request_with_the_difference_and_the_manager_is_notified(): void
    {
        $club = $this->club();
        [$current, $quarterly] = $this->sale($club);
        $manager = $this->staff($club, 'manager');

        $this->askUpgrade($this->staff($club, 'reception'), $current, $quarterly)->assertSessionHasNoErrors();

        $r = $this->last($club);
        $this->assertSame([MembershipRequest::UPGRADE, MembershipRequest::PENDING, '25.000'], [$r->type, $r->status, $r->difference]);
        $this->asTenant($club, fn () => $this->assertTrue(StaffNotification::where('user_id', $manager->id)->where('kind', 'membership')->exists()));
    }

    public function test_approving_an_upgrade_waits_for_the_desk_to_collect_exactly_that(): void
    {
        $club = $this->club();
        [$current, $quarterly] = $this->sale($club);
        $reception = $this->staff($club, 'reception');
        $this->askUpgrade($reception, $current, $quarterly);
        $r = $this->last($club);

        $this->actingAs($this->owner($club))->post(route('club.membership-requests.approve', $r))->assertSessionHasNoErrors();
        $this->assertSame(MembershipRequest::APPROVED, $r->fresh()->status);
        $this->asTenant($club, fn () => $this->assertSame(Membership::ACTIVE, Membership::findOrFail($current->id)->status, 'nothing changes before the money'));

        $this->collect($reception, $r, (string) Str::uuid())->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($r, $current) {
            $done = MembershipRequest::findOrFail($r->id);
            $this->assertSame(MembershipRequest::DONE, $done->status);
            $this->assertSame('25.000', $done->result->invoice->total);
            $this->assertSame(Membership::CANCELLED, Membership::findOrFail($current->id)->status);
        });
    }

    public function test_a_start_date_request_runs_on_approval(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $plan = $this->plan($club);
        $m = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $plan, 'new', [], ['method' => 'cash']));

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.membership-requests.store', $m), ['type' => 'start_date', 'starts_on' => '2026-12-20', 'reason' => 'سافرت'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner($club))->post(route('club.membership-requests.approve', $this->last($club)))->assertSessionHasNoErrors();

        $this->assertSame(MembershipRequest::DONE, $this->last($club)->status);
        $this->asTenant($club, fn () => $this->assertSame('2026-12-20', Membership::findOrFail($m->id)->starts_on->toDateString()));
    }

    public function test_approval_refuses_when_the_price_changed_since(): void
    {
        $club = $this->club();
        [$current, $quarterly] = $this->sale($club);
        $this->askUpgrade($this->staff($club, 'reception'), $current, $quarterly);
        $this->asTenant($club, fn () => MembershipPlan::whereKey($quarterly->id)->update(['price' => 45]));

        $this->actingAs($this->owner($club))->post(route('club.membership-requests.approve', $this->last($club)))->assertSessionHasErrors('request');

        $this->assertSame(MembershipRequest::PENDING, $this->last($club)->status);
    }

    public function test_collecting_twice_charges_once(): void
    {
        $club = $this->club();
        [$current, $quarterly] = $this->sale($club);
        $reception = $this->staff($club, 'reception');
        $this->askUpgrade($reception, $current, $quarterly);
        $r = $this->last($club);
        $this->actingAs($this->owner($club))->post(route('club.membership-requests.approve', $r));

        $this->collect($reception, $r, 'key-1')->assertSessionHasNoErrors();
        $this->collect($reception, $r, 'key-2')->assertSessionHasErrors('request');

        $this->assertSame(2, $this->asTenant($club, fn () => Invoice::count()), 'the sale and one difference, not two');
    }

    public function test_one_open_request_per_membership(): void
    {
        $club = $this->club();
        [$current, $quarterly] = $this->sale($club);
        $reception = $this->staff($club, 'reception');
        $this->askUpgrade($reception, $current, $quarterly)->assertSessionHasNoErrors();

        $this->askUpgrade($reception, $current, $quarterly)->assertSessionHasErrors('request');
    }

    public function test_someone_with_the_permission_is_told_to_do_it_directly(): void
    {
        $club = $this->club();
        [$current, $quarterly] = $this->sale($club);

        $this->askUpgrade($this->owner($club), $current, $quarterly)->assertSessionHasErrors('request');
    }

    public function test_reception_cannot_approve_and_can_withdraw_her_own(): void
    {
        $club = $this->club();
        [$current, $quarterly] = $this->sale($club);
        $reception = $this->staff($club, 'reception');
        $this->askUpgrade($reception, $current, $quarterly);
        $r = $this->last($club);

        $this->actingAs($reception)->post(route('club.membership-requests.approve', $r))->assertForbidden();
        $this->actingAs($reception)->post(route('club.membership-requests.withdraw', $r))->assertSessionHasNoErrors();

        $this->assertSame(MembershipRequest::WITHDRAWN, $r->fresh()->status);
    }

    public function test_a_direct_change_is_refused_while_a_request_is_open(): void
    {
        $club = $this->club();
        [$current, $quarterly] = $this->sale($club);
        $this->askUpgrade($this->staff($club, 'reception'), $current, $quarterly);

        $this->actingAs($this->owner($club))->post(route('club.memberships.start-date', $current), ['starts_on' => '2026-12-20', 'reason' => 'خطأ'])->assertSessionHasErrors('request');
    }

    public function test_a_membership_of_another_club_is_not_found(): void
    {
        $other = $this->club('B');
        [$foreign] = $this->sale($other);
        $club = $this->club();
        $plan = $this->plan($club, ['price' => 40]);

        $this->askUpgrade($this->staff($club, 'reception'), $foreign, $plan)->assertNotFound();
    }
}
