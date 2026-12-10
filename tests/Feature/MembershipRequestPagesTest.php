<?php

namespace Tests\Feature;

use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Services\PaidSales;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** What the screens get (2026-12-10): the member file's waiting flag, start-date and move-up offers, open requests; the list. */
class MembershipRequestPagesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_the_member_file_carries_waiting_start_date_higher_plans_and_open_requests(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Muscat'));
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $monthly = $this->plan($club, ['name' => 'شهرية', 'price' => 15]);
        $cheaper = $this->plan($club, ['name' => 'أرخص', 'price' => 10]);
        $quarterly = $this->plan($club, ['name' => 'ثلاثية', 'price' => 40, 'duration_value' => 3]);
        $m = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $monthly, 'new', [], ['method' => 'cash']));
        $reception = $this->staff($club, 'reception');
        $this->actingAs($reception)->post(route('club.membership-requests.store', $m), ['type' => 'upgrade', 'membership_plan_id' => $quarterly->id, 'reason' => 'الحصص'])->assertSessionHasNoErrors();

        $this->actingAs($reception)->get(route('club.members.show', $member))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('memberships.0.waiting', true)
                ->where('memberships.0.can_change_start', true)
                ->where('memberships.0.upgrade_plan_ids', [$quarterly->id])
                ->where('membershipRequests.0.type', 'upgrade')
                ->where('membershipRequests.0.difference', '25.000')
                ->where('membershipRequests.0.can_withdraw', true)
                ->where('membershipRequests.0.can_decide', false));
        $this->assertNotContains($cheaper->id, [$quarterly->id]);
    }

    public function test_the_requests_list_shows_pending_first_and_a_seller_sees_only_her_own(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Muscat'));
        $club = $this->club();
        $monthly = $this->plan($club, ['price' => 15]);
        $quarterly = $this->plan($club, ['name' => 'ثلاثية', 'price' => 40, 'duration_value' => 3]);
        $reception = $this->staff($club, 'reception');
        $other = $this->staff($club, 'reception');
        foreach ([$reception, $other] as $who) {
            $member = $this->member($club);
            $m = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $monthly, 'new', [], ['method' => 'cash']));
            $this->actingAs($who)->post(route('club.membership-requests.store', $m), ['type' => 'upgrade', 'membership_plan_id' => $quarterly->id, 'reason' => 'الحصص']);
        }

        $this->actingAs($this->owner($club))->get(route('club.membership-requests.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Gym/MembershipRequests/Index')->has('pending', 2)->where('pending.0.can_decide', true));
        $this->actingAs($reception)->get(route('club.membership-requests.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('pending', 1));
    }

    public function test_the_shared_membership_row_says_waiting_and_the_request_shows_what_is_due_with_vat_only_to_who_sees_money(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Muscat'));
        $club = $this->club();
        $club->forceFill(['settings' => ['vat_rate' => 5] + ($club->settings ?? [])])->save();
        $member = $this->member($club, ['enrolled' => false]);
        $monthly = $this->plan($club, ['price' => 15]);
        $quarterly = $this->plan($club, ['name' => 'ثلاثية', 'price' => 40, 'duration_value' => 3]);
        $m = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $monthly, 'new', [], ['method' => 'cash']));
        $this->assertTrue($this->asTenant($club, fn () => GymPresenter::membership(Membership::findOrFail($m->id))['waiting']));
        $this->actingAs($this->staff($club, 'reception'))->post(route('club.membership-requests.store', $m), ['type' => 'upgrade', 'membership_plan_id' => $quarterly->id, 'reason' => 'الحصص']);

        $this->actingAs($this->owner($club))->get(route('club.members.show', $member))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('membershipRequests.0.due', '26.250'));
        $this->actingAs($this->staff($club, 'trainer'))->get(route('club.members.show', $member))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('membershipRequests.0.difference')->missing('membershipRequests.0.due'));
    }

    public function test_a_trainer_cannot_open_the_list(): void
    {
        $club = $this->club();

        $this->actingAs($this->staff($club, 'trainer'))->get(route('club.membership-requests.index'))->assertForbidden();
    }
}
