<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipFreeze;
use App\Modules\Gym\Services\MembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A freeze from a start date to a return date (owner's decision, 2026-12-01): one set for a later day waits with the
 * membership active, starts by itself, ends by itself and moves the end date; it can be called off before it starts,
 * and every freeze is listed on the member's page.
 */
class MembershipFreezeDatesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_a_freeze_set_for_later_starts_and_ends_by_itself_and_extends_the_membership(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $m = $this->activeMembership($club, $member, $this->plan($club, ['max_freeze_days' => 30, 'max_freezes' => 2]));
        $end = $m->ends_on;
        $start = today()->addDays(3);

        $this->actingAs($this->owner($club))->post(route('club.memberships.freeze', $m), [
            'starts_on' => $start->toDateString(), 'ends_on' => $start->copy()->addDays(7)->toDateString(), 'reason' => 'سفر',
        ])->assertSessionHasNoErrors();
        $this->assertSame(Membership::ACTIVE, $m->fresh()->status, 'active until the day it starts');
        $this->asTenant($club, fn () => $this->assertSame($start->toDateString(), MembershipFreeze::sole()->starts_on->toDateString()));

        // Only one at a time.
        $this->actingAs($this->owner($club))->post(route('club.memberships.freeze', $m), ['starts_on' => today()->toDateString()])->assertSessionHasErrors('starts_on');

        $this->actingAs($this->owner($club))->get(route('club.members.show', $member))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('memberships.0.freezes.0.state', 'scheduled')->where('memberships.0.freezes.0.reason', 'سفر'));

        $run = fn (CarbonImmutable $day) => $this->asTenant($club, fn () => app(MembershipService::class)->runDailyTransitions($day));
        $run(CarbonImmutable::parse($start)->subDay());
        $this->assertSame(Membership::ACTIVE, $m->fresh()->status);
        $run(CarbonImmutable::parse($start));
        $this->assertSame(Membership::FROZEN, $m->fresh()->status);
        $run(CarbonImmutable::parse($start)->addDays(7));
        $m->refresh();
        $this->assertSame(Membership::ACTIVE, $m->status);
        $this->assertSame($end->addDays(7)->toDateString(), $m->ends_on->toDateString());
        $this->assertSame(7, $m->freeze_days_used);
    }

    public function test_a_scheduled_freeze_called_off_is_not_counted_and_a_freeze_from_today_can_end_early(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $m = $this->activeMembership($club, $member, $this->plan($club, ['max_freeze_days' => 30, 'max_freezes' => 1]));

        $this->actingAs($this->owner($club))->post(route('club.memberships.freeze', $m), ['starts_on' => today()->addDays(5)->toDateString(), 'ends_on' => today()->addDays(9)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(1, $m->fresh()->freezes_count);
        $this->actingAs($this->owner($club))->post(route('club.memberships.freeze.cancel', $m))->assertSessionHasNoErrors();
        $this->assertSame(0, $m->fresh()->freezes_count, 'called off: not one of her freezes');
        $this->asTenant($club, fn () => $this->assertSame(0, MembershipFreeze::count()));

        // From today to a return date: frozen at once; resumed early, only the days spent are added.
        $this->actingAs($this->owner($club))->post(route('club.memberships.freeze', $m), ['ends_on' => today()->addDays(10)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(Membership::FROZEN, $m->fresh()->status);
        $this->asTenant($club, fn () => $this->assertSame(today()->addDays(10)->toDateString(), MembershipFreeze::sole()->planned_end_on->toDateString()));

        // A return date before the start is refused.
        $other = $this->activeMembership($club, $this->member($club), $this->plan($club));
        $this->actingAs($this->owner($club))->post(route('club.memberships.freeze', $other), ['starts_on' => today()->addDays(4)->toDateString(), 'ends_on' => today()->addDays(2)->toDateString()])->assertSessionHasErrors('ends_on');
    }

    public function test_a_freeze_without_a_return_date_says_the_day_it_ends_by_itself(): void
    {
        // RCP-08: with days allowed, a freeze left open takes them all and ends by itself; only without a limit is it resumed by hand.
        $club = $this->club();
        $m = $this->activeMembership($club, $this->member($club), $this->plan($club, ['max_freeze_days' => 7, 'max_freezes' => 2]));

        $this->actingAs($this->owner($club))->post(route('club.memberships.freeze', $m), [])
            ->assertSessionHas('success', fn (string $text) => str_contains($text, 'يُستأنف تلقائيًا في '.today()->addDays(7)->toDateString()) && ! str_contains($text, 'يدويًا'));
        $this->asTenant($club, fn () => $this->assertSame(today()->addDays(7)->toDateString(), MembershipFreeze::sole()->planned_end_on->toDateString()));

        $open = $this->activeMembership($club, $this->member($club), $this->plan($club, ['max_freeze_days' => 0, 'max_freezes' => 0]));
        $this->actingAs($this->owner($club))->post(route('club.memberships.freeze', $open), [])
            ->assertSessionHas('success', fn (string $text) => str_contains($text, 'يدويًا'));
    }

    public function test_the_member_page_says_when_no_freeze_is_left_and_the_server_refuses_one(): void
    {
        // RCP-13: the freeze button goes once the plan's freezes (or days) are used; the server refuses as before.
        $club = $this->club();
        $member = $this->member($club);
        $m = $this->activeMembership($club, $member, $this->plan($club, ['max_freeze_days' => 30, 'max_freezes' => 1]));
        $owner = $this->owner($club);

        $this->actingAs($owner)->get(route('club.members.show', $member))->assertInertia(fn (AssertableInertia $p) => $p->where('memberships.0.freeze_refusal', null));

        $this->actingAs($owner)->post(route('club.memberships.freeze', $m), ['ends_on' => today()->addDays(3)->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('club.memberships.resume', $m))->assertSessionHasNoErrors();

        $this->actingAs($owner)->get(route('club.members.show', $member))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('memberships.0.freeze_refusal', 'تم استهلاك عدد مرات التجميد المسموحة.'));
        $this->actingAs($owner)->post(route('club.memberships.freeze', $m), [])->assertSessionHasErrors();
        $this->assertSame(Membership::ACTIVE, $m->fresh()->status);

        // Days used up: the same.
        $days = $this->activeMembership($club, $other = $this->member($club), $this->plan($club, ['max_freeze_days' => 5, 'max_freezes' => 0]));
        $this->asTenant($club, fn () => $days->forceFill(['freeze_days_used' => 5])->save());
        $this->actingAs($owner)->get(route('club.members.show', $other))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('memberships.0.freeze_refusal', 'تم استهلاك أيام التجميد المسموحة.'));
    }
}
