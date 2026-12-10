<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Services\PaidSales;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** Changing the start date (2026-12-10): only of a membership she has not used yet, from today on, keeping its length. */
class MembershipStartDateTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Muscat'));
    }

    private function sold(Tenant $club, $member = null, string $mode = 'new'): Membership
    {
        $member ??= $this->member($club);
        $plan = $this->plan($club, ['duration_value' => 30, 'duration_unit' => 'day']);

        return $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $plan, $mode, [], ['method' => 'cash']));
    }

    public function test_an_unused_membership_moves_to_a_new_start_and_keeps_its_length(): void
    {
        $club = $this->club();
        $m = $this->sold($club);

        $this->actingAs($this->owner($club))->post(route('club.memberships.start-date', $m), ['starts_on' => '2026-12-20', 'reason' => 'سافرت'])->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($m) {
            $fresh = Membership::findOrFail($m->id);
            $this->assertSame(['2026-12-20', '2027-01-18', Membership::SCHEDULED], [$fresh->starts_on->toDateString(), $fresh->ends_on->toDateString(), $fresh->status]);
            $this->assertTrue($fresh->events()->where('type', 'start_changed')->exists());
        });
    }

    public function test_a_used_membership_or_a_past_date_is_refused(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $m = $this->sold($club);

        $this->actingAs($owner)->post(route('club.memberships.start-date', $m), ['starts_on' => '2026-12-09', 'reason' => 'خطأ'])->assertSessionHasErrors();
        $this->actingAs($owner)->postJson(route('club.checkins.store'), ['member_id' => $m->member_id])->assertOk()->assertJson(['allowed' => true]);
        $this->actingAs($owner)->post(route('club.memberships.start-date', $m), ['starts_on' => '2026-12-20', 'reason' => 'سافرت'])->assertSessionHasErrors();

        $this->asTenant($club, fn () => $this->assertSame('2026-12-10', Membership::findOrFail($m->id)->starts_on->toDateString()));
    }

    public function test_later_periods_move_with_it(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $m = $this->sold($club, $member);
        $renewal = $this->sold($club, $member, 'renewal');
        $before = $this->asTenant($club, fn () => Membership::findOrFail($renewal->id)->starts_on);

        $this->actingAs($this->owner($club))->post(route('club.memberships.start-date', $m), ['starts_on' => '2026-12-15', 'reason' => 'سافرت'])->assertSessionHasNoErrors();

        $this->asTenant($club, fn () => $this->assertSame($before->addDays(5)->toDateString(), Membership::findOrFail($renewal->id)->starts_on->toDateString()));
    }

    public function test_a_waiting_membership_given_a_date_waits_no_more(): void
    {
        $club = $this->club();
        $m = $this->sold($club, $this->member($club, ['enrolled' => false]));

        $this->actingAs($this->owner($club))->post(route('club.memberships.start-date', $m), ['starts_on' => '2026-12-12', 'reason' => 'تبدأ السبت'])->assertSessionHasNoErrors();

        $this->asTenant($club, fn () => $this->assertFalse(Membership::findOrFail($m->id)->isWaiting()));
    }

    public function test_reception_without_the_permission_is_forbidden(): void
    {
        $club = $this->club();
        $m = $this->sold($club);

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.memberships.start-date', $m), ['starts_on' => '2026-12-20', 'reason' => 'سافرت'])->assertForbidden();
    }
}
