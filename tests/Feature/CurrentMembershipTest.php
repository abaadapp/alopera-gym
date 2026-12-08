<?php

namespace Tests\Feature;

use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A member's current and upcoming membership (RCP-01): a paid renewal waiting to start must not hide the membership
 * running now — on the member alone, in a list loaded with eager loading, and in what reception's search answers.
 */
class CurrentMembershipTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function svc(): MembershipService
    {
        return app(MembershipService::class);
    }

    private function pay(Membership $m): void
    {
        $invoice = $m->invoice()->first();
        app(PaymentService::class)->record($invoice, $invoice->balance(), 'cash');
    }

    /** @return array{0: Membership, 1: Membership} the running membership and its paid renewal */
    private function activeWithScheduledRenewal($club, Member $member): array
    {
        $current = $this->activeMembership($club, $member);

        $renewal = $this->asTenant($club, function () use ($member) {
            $renewal = $this->svc()->renew($member);
            $this->pay($renewal);

            return $renewal->fresh();
        });
        $this->assertSame(Membership::SCHEDULED, $renewal->status);
        $this->assertTrue($renewal->ends_on->gt($current->ends_on));

        return [$current, $renewal];
    }

    private function assertCurrentAndUpcoming($club, Member $member, Membership $current, ?Membership $upcoming): void
    {
        $this->asTenant($club, function () use ($member, $current, $upcoming) {
            // One member, lazily loaded and queried through the relation.
            $fresh = Member::findOrFail($member->id);
            $this->assertSame($current->id, $fresh->currentMembership?->id);
            $this->assertSame($upcoming?->id, $fresh->upcomingMembership?->id);
            $this->assertSame($current->id, $fresh->currentMembership()->first()?->id);

            // A list with eager loading (members list, search, export, campaigns).
            $listed = Member::with(['currentMembership', 'upcomingMembership'])->orderBy('id')->get()->keyBy('id');
            $this->assertSame($current->id, $listed[$member->id]->currentMembership?->id);
            $this->assertSame($upcoming?->id, $listed[$member->id]->upcomingMembership?->id);
        });
    }

    public function test_a_scheduled_renewal_does_not_hide_the_running_membership(): void
    {
        $club = $this->club();
        $other = $this->member($club);
        $otherCurrent = $this->activeMembership($club, $other);
        $member = $this->member($club);
        [$current, $renewal] = $this->activeWithScheduledRenewal($club, $member);

        $this->assertCurrentAndUpcoming($club, $member, $current, $renewal);
        $this->assertCurrentAndUpcoming($club, $other, $otherCurrent, null);

        // What reception and the point of sale see when they look the member up.
        $this->actingAs($this->owner($club))->getJson(route('club.members.search', ['q' => $member->full_name]))
            ->assertOk()
            ->assertJsonPath('0.id', $member->id)
            ->assertJsonPath('0.membership.id', $current->id)
            ->assertJsonPath('0.membership.status', Membership::ACTIVE);
    }

    public function test_an_upgraded_membership_with_a_scheduled_renewal_stays_current(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $first = $this->activeMembership($club, $member, $this->plan($club, ['price' => 20]));
        $better = $this->plan($club, ['name' => 'Gold', 'price' => 40]);

        $upgrade = $this->asTenant($club, function () use ($first, $better) {
            $upgrade = $this->svc()->upgrade($first, $better);
            $this->pay($upgrade);

            return $upgrade->fresh();
        });
        $this->assertSame(Membership::ACTIVE, $upgrade->status);
        $this->assertSame(Membership::KIND_UPGRADE, $upgrade->kind);

        $renewal = $this->asTenant($club, function () use ($member) {
            $renewal = $this->svc()->renew($member);
            $this->pay($renewal);

            return $renewal->fresh();
        });
        $this->assertSame(Membership::SCHEDULED, $renewal->status);

        $this->assertCurrentAndUpcoming($club, $member, $upgrade, $renewal);
    }

    public function test_a_frozen_membership_with_a_scheduled_renewal_stays_current(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        [$current, $renewal] = $this->activeWithScheduledRenewal($club, $member);

        $frozen = $this->asTenant($club, fn () => $this->svc()->freeze($current->fresh(), 5)->fresh());
        $this->assertSame(Membership::FROZEN, $frozen->status);

        $this->assertCurrentAndUpcoming($club, $member, $frozen, $renewal->fresh());
    }

    public function test_a_later_cancelled_sale_does_not_hide_the_scheduled_renewal(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        [$current, $renewal] = $this->activeWithScheduledRenewal($club, $member);

        // A second renewal sold and then withdrawn: newer than the scheduled one, but neither upcoming nor current.
        $this->asTenant($club, fn () => $this->svc()->cancel($this->svc()->renew($member), 'test'));

        $this->assertCurrentAndUpcoming($club, $member, $current, $renewal);
    }
}
