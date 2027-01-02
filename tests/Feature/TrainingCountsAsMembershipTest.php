<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Access\AccessControlService;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Services\PtService;
use App\Modules\Messaging\Services\AudienceBuilder;
use App\Modules\Reports\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A paid personal training package counts as a membership (owner's decision, 2027-01-02): while it is active its holder
 * may have her prints taken on the door device, is let in, and is counted and listed as an active subscriber. Not an
 * unpaid, finished or expired package, and not a nutrition one. Classes are still booked with a membership only.
 */
class TrainingCountsAsMembershipTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function package(Tenant $club, Member $member, string $service = 'training', bool $paid = true): PtSubscription
    {
        return $this->asTenant($club, function () use ($member, $service, $paid) {
            $package = PtPackage::create(['name' => 'باقة التدريب الشخصي', 'service' => $service, 'sessions_count' => 12, 'price' => 100, 'validity_days' => null]);
            $subscription = app(PtService::class)->sell($member, $package);
            if ($paid) {
                app(PaymentService::class)->record($subscription->invoice()->first(), $subscription->price, 'cash');
            }

            return $subscription->fresh();
        });
    }

    private function reasonFor(Tenant $club, Member $member): string
    {
        return $this->asTenant($club, fn () => app(AccessControlService::class)->evaluate($member->fresh())->reason);
    }

    public function test_her_prints_are_taken_on_the_door_device_and_she_is_let_in(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $device = $this->asTenant($club, function () {
            $device = new AccessDevice(['name' => 'جهاز البوابة', 'type' => 'fingerprint', 'driver' => 'zkteco_push', 'serial_number' => 'AJE1260501144', 'purpose' => 'members', 'direction' => 'in']);
            $device->issueToken();
            $device->save();

            return $device;
        });
        $member = $this->member($club, ['enrolled' => false]);
        $this->package($club, $member);

        $this->actingAs($owner)->getJson(route('club.members.device-enrollment', $member))->assertJson(['eligible' => true, 'ineligible_reason' => null]);
        $this->actingAs($owner)->postJson(route('club.members.device-enrollment.store', $member), ['device_id' => $device->id])->assertOk();
        $this->assertSame(3, $this->asTenant($club, fn () => DeviceCommand::where('member_id', $member->id)->count()));

        $this->actingAs($owner)->postJson(route('club.checkins.store'), ['member_id' => $member->id])->assertOk()
            ->assertJson(['allowed' => true, 'membership' => ['plan' => 'باقة التدريب الشخصي', 'ends_on' => null, 'days_left' => null, 'sessions_left' => 12]]);
        $this->assertSame(0, $this->asTenant($club, fn () => (int) PtSubscription::sole()->sessions_used), 'an entry uses no session');
    }

    public function test_an_unpaid_finished_expired_or_nutrition_package_does_not_count(): void
    {
        $club = $this->club();
        $unpaid = $this->member($club);
        $this->package($club, $unpaid, paid: false);
        $nutrition = $this->member($club);
        $this->package($club, $nutrition, 'nutrition');
        $finished = $this->member($club);
        $done = $this->package($club, $finished);
        $expired = $this->member($club);
        $over = $this->package($club, $expired);
        // Ended yesterday, before the nightly job marks it expired.
        $this->asTenant($club, function () use ($done, $over) {
            $done->forceFill(['status' => PtSubscription::COMPLETED, 'sessions_used' => 12])->save();
            $over->forceFill(['starts_on' => today()->subDays(30), 'expires_on' => today()->subDay()])->save();
        });

        foreach (compact('unpaid', 'nutrition', 'finished', 'expired') as $case => $member) {
            $this->assertSame('no_membership', $this->reasonFor($club, $member), $case);
            $this->assertFalse($this->asTenant($club, fn () => $member->fresh()->hasPaidMembership()), $case);
        }
    }

    public function test_it_lets_her_in_after_her_membership_ended_but_not_when_she_is_blocked(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $membership = $this->activeMembership($club, $member);
        $this->asTenant($club, fn () => $membership->forceFill(['status' => Membership::EXPIRED, 'starts_on' => today()->subDays(40), 'ends_on' => today()->subDays(10)])->save());
        $this->assertSame('membership_expired', $this->reasonFor($club, $member));

        $this->package($club, $member);
        $this->assertSame('ok', $this->reasonFor($club, $member));

        $this->asTenant($club, fn () => $member->fresh()->forceFill(['status' => Member::BLOCKED])->save());
        $this->assertSame('member_blocked', $this->reasonFor($club, $member));
    }

    public function test_she_is_listed_counted_and_written_to_as_an_active_subscriber(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $trainee = $this->member($club, ['marketing_opt_in' => true, 'whatsapp_opt_in' => true]);
        $this->package($club, $trainee);
        $both = $this->member($club, ['marketing_opt_in' => true, 'whatsapp_opt_in' => true]);
        $this->activeMembership($club, $both);
        $this->package($club, $both);
        $none = $this->member($club);

        $this->actingAs($owner)->get(route('club.members.index', ['membership' => 'active', 'sort' => 'joined']))
            ->assertInertia(fn (Assert $p) => $p->where('members.total', 2)->where('members.data.0.id', $trainee->id)
                ->where('members.data.0.membership', null)->where('members.data.0.training.plan', 'باقة التدريب الشخصي')->where('members.data.0.training.sessions_left', 12));
        $this->actingAs($owner)->get(route('club.members.index', ['membership' => 'expired']))
            ->assertInertia(fn (Assert $p) => $p->where('members.total', 1)->where('members.data.0.id', $none->id));

        $this->asTenant($club, function () use ($trainee, $both) {
            $this->assertSame(2, app(ReportService::class)->dashboard()['kpis']['active_members'], 'each subscriber once');
            $this->assertEqualsCanonicalizing([$trainee->id, $both->id], app(AudienceBuilder::class)->query(['segment' => 'active'])->pluck('id')->all());
        });
    }
}
