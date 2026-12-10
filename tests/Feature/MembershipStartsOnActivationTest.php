<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Gym\Events\MembershipActivated;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\TemplateCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A new member's paid membership starts on her first day (owner's rule, 2026-12-10): the day she is enrolled or first let
 * in, whichever comes first. Until then neither the clock starts nor ends it; the invoice never changes.
 */
class MembershipStartsOnActivationTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function at(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse($day.' 10:00', 'Asia/Muscat'));
    }

    private function sold(Tenant $club, Member $member, array $options = []): Membership
    {
        $plan = $this->plan($club);

        return $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $plan, 'new', $options, ['method' => 'cash']));
    }

    private function fresh(Tenant $club, Membership $m): Membership
    {
        return $this->asTenant($club, fn () => Membership::findOrFail($m->id));
    }

    public function test_a_new_member_not_enrolled_waits_and_starts_on_enrollment_day(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $membership = $this->sold($club, $member);
        $this->assertTrue($this->fresh($club, $membership)->isWaiting());

        $this->at('2026-12-08');
        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])->assertSessionHasNoErrors();

        $m = $this->fresh($club, $membership);
        $this->assertSame([Membership::ACTIVE, '2026-12-08', '2027-01-07', false], [$m->status, $m->starts_on->toDateString(), $m->ends_on->toDateString(), $m->isWaiting()]);
        $this->assertTrue($this->asTenant($club, fn () => $m->events()->where('type', 'started_on_activation')->exists()));
    }

    public function test_her_first_allowed_entry_starts_it_when_it_comes_first(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $membership = $this->sold($club, $member);

        $this->at('2026-12-05');
        $this->actingAs($this->owner($club))->postJson(route('club.checkins.store'), ['member_id' => $member->id])->assertOk()->assertJson(['allowed' => true]);

        $m = $this->fresh($club, $membership);
        $this->assertSame([Membership::ACTIVE, '2026-12-05'], [$m->status, $m->starts_on->toDateString()]);
    }

    public function test_enrollment_after_the_entry_changes_nothing(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $membership = $this->sold($club, $member);
        $this->at('2026-12-05');
        $this->actingAs($this->owner($club))->postJson(route('club.checkins.store'), ['member_id' => $member->id])->assertOk();

        $this->at('2026-12-07');
        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1']);

        $this->assertSame('2026-12-05', $this->fresh($club, $membership)->starts_on->toDateString());
    }

    public function test_a_waiting_membership_never_expires_or_starts_by_the_daily_job_and_she_can_still_be_enrolled(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $membership = $this->sold($club, $member);

        $this->at('2027-02-15');
        $this->asTenant($club, fn () => app(MembershipService::class)->runDailyTransitions(CarbonImmutable::parse('2027-02-15')));
        $this->assertTrue($this->fresh($club, $membership)->isWaiting());
        $this->assertTrue($this->asTenant($club, fn () => Member::findOrFail($member->id)->hasPaidMembership()));

        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('2027-03-14', $this->fresh($club, $membership)->ends_on->toDateString());
    }

    public function test_a_start_date_chosen_by_staff_wins(): void
    {
        $this->at('2026-12-10');
        $club = $this->club();
        $membership = $this->sold($club, $this->member($club, ['enrolled' => false]), ['starts_on' => '2026-12-07']);

        $m = $this->fresh($club, $membership);
        $this->assertSame([Membership::ACTIVE, '2026-12-07', false], [$m->status, $m->starts_on->toDateString(), $m->isWaiting()]);
    }

    public function test_an_already_enrolled_member_and_a_renewal_never_wait(): void
    {
        $this->at('2026-12-10');
        $club = $this->club();
        $enrolled = $this->member($club);
        $this->assertFalse($this->fresh($club, $this->sold($club, $enrolled))->isWaiting());

        $plan = $this->plan($club);
        $renewal = $this->asTenant($club, fn () => app(PaidSales::class)->membership($enrolled, $plan, 'renewal', [], ['method' => 'cash']));
        $this->assertFalse($this->fresh($club, $renewal)->isWaiting());
    }

    public function test_the_activation_message_goes_when_it_starts_with_the_real_dates_not_at_payment(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        Http::fake();
        $this->asTenant($club, function () {
            TenantIntegration::create(['provider' => 'whatsapp', 'is_enabled' => true, 'credentials' => ['phone_number_id' => 'PNID-9', 'access_token' => 'EAAG-test'], 'public_identifier' => 'PNID-9']);
            TemplateCatalog::seedDefaults();
            MessageTemplate::query()->update(['status' => 'approved']);
        });
        $member = $this->member($club, ['enrolled' => false, 'whatsapp_opt_in' => true]);
        $membership = $this->sold($club, $member);
        $this->assertFalse($this->asTenant($club, fn () => Message::where('member_id', $member->id)->where('template_key', 'membership_activated')->exists()));

        $this->at('2026-12-08');
        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1']);

        $this->assertSame(1, $this->asTenant($club, fn () => Message::where('member_id', $member->id)->where('template_key', 'membership_activated')->count()));
    }

    public function test_a_renewal_sold_while_she_waits_follows_her_first_period(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $plan = $this->plan($club);
        $first = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $plan, 'new', [], ['method' => 'cash']));
        $renewal = $this->asTenant($club, fn () => app(PaidSales::class)->membership($member, $plan, 'renewal', [], ['method' => 'cash']));

        $this->at('2027-01-05');
        $this->asTenant($club, fn () => app(MembershipService::class)->runDailyTransitions(CarbonImmutable::parse('2027-01-05')));
        $this->assertSame(Membership::SCHEDULED, $this->fresh($club, $renewal)->status, 'held behind the period still waiting');

        $this->actingAs($this->owner($club))->postJson(route('club.checkins.store'), ['member_id' => $member->id])->assertOk()->assertJson(['allowed' => true]);

        $f = $this->fresh($club, $first);
        $r = $this->fresh($club, $renewal);
        $this->assertSame([Membership::ACTIVE, '2027-01-05'], [$f->status, $f->starts_on->toDateString()]);
        $this->assertSame($f->ends_on->addDay()->toDateString(), $r->starts_on->toDateString());
    }

    public function test_a_new_sale_is_refused_while_one_waits(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $this->sold($club, $member);

        $this->expectException(BusinessRuleException::class);
        $this->sold($club, $member);
    }

    public function test_a_new_start_date_for_a_waiting_membership_announces_it(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        $membership = $this->sold($club, $this->member($club, ['enrolled' => false]));
        Event::fake([MembershipActivated::class]);

        $this->asTenant($club, fn () => app(MembershipService::class)->changeStart(Membership::findOrFail($membership->id), CarbonImmutable::parse('2026-12-05'), 'تبدأ الجمعة'));

        Event::assertDispatched(MembershipActivated::class);
    }

    public function test_the_invoice_is_unchanged_when_it_starts(): void
    {
        $this->at('2026-12-01');
        $club = $this->club();
        $member = $this->member($club, ['enrolled' => false]);
        $membership = $this->sold($club, $member);
        $before = $this->asTenant($club, fn () => $membership->invoice()->first()->only(['total', 'paid_total', 'issued_on', 'status']));

        $this->at('2026-12-08');
        $this->actingAs($this->owner($club))->post(route('club.members.enroll', $member), ['face' => '1', 'fingerprint' => '1']);

        $this->assertEquals($before, $this->asTenant($club, fn () => $membership->invoice()->first()->only(['total', 'paid_total', 'issued_on', 'status'])));
    }
}
