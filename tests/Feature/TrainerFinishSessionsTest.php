<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\BookingService;
use App\Modules\Gym\Services\PtService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The trainer and the nutritionist finish their own sessions (#263): the trainer ends her class once it has started
 * (the unmarked become absent, the class «منتهية»), her screen is her week from the system with what is still open,
 * and the nutritionist closes her own follow-ups. Never another's, never before the start.
 */
class TrainerFinishSessionsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_the_trainer_ends_her_started_class_and_the_unmarked_become_absent(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->trainerUser($club, 'trainer');
        $session = $this->classSession($club, null, ['trainer_id' => $mine->id, 'starts_at' => now()->addHour()]);
        [$came, $missed] = [$this->book($club, $session), $this->book($club, $session)];

        $this->travel(65)->minutes();
        $this->actingAs($user)->post(route('club.bookings.attendance', $came), ['status' => 'attended'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('club.trainer.complete', $session))->assertRedirect()->assertSessionHas('success');

        $this->asTenant($club, function () use ($session, $came, $missed) {
            $this->assertSame(ClassSession::COMPLETED, $session->fresh()->status);
            $this->assertSame(Booking::ATTENDED, $came->fresh()->status);
            $this->assertSame(Booking::NO_SHOW, $missed->fresh()->status);
        });
        $this->assertDatabaseHas('audit_logs', ['event' => 'class_session.completed', 'subject_id' => $session->id]);

        // Attendance stays correctable once it has ended.
        $this->actingAs($user)->post(route('club.bookings.attendance', $missed), ['status' => 'attended'])->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame(Booking::ATTENDED, $missed->fresh()->status));
        // Ending it twice is refused.
        $this->actingAs($user)->post(route('club.trainer.complete', $session))->assertSessionHasErrors();
    }

    public function test_a_class_is_never_ended_early_by_another_trainer_or_once_cancelled(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->trainerUser($club, 'trainer');
        $other = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));
        $future = $this->classSession($club, null, ['trainer_id' => $mine->id, 'starts_at' => now()->addHours(3)]);
        $colleagues = $this->classSession($club, null, ['trainer_id' => $other->id, 'starts_at' => now()->subMinutes(30)]);
        $cancelled = $this->classSession($club, null, ['trainer_id' => $mine->id, 'starts_at' => now()->subMinutes(30)]);
        $this->asTenant($club, fn () => $cancelled->forceFill(['status' => ClassSession::CANCELLED])->save());

        $this->actingAs($user)->post(route('club.trainer.complete', $future))->assertSessionHasErrors();
        $this->actingAs($user)->post(route('club.trainer.complete', $colleagues))->assertForbidden();
        $this->actingAs($user)->post(route('club.trainer.complete', $cancelled))->assertSessionHasErrors();

        // The nutritionist marks no class.
        [$nutritionist] = $this->trainerUser($club, 'nutritionist');
        $this->actingAs($nutritionist)->post(route('club.trainer.complete', $colleagues))->assertForbidden();

        $this->asTenant($club, function () use ($future, $colleagues) {
            $this->assertSame(ClassSession::SCHEDULED, $future->fresh()->status);
            $this->assertSame(ClassSession::SCHEDULED, $colleagues->fresh()->status);
        });
    }

    public function test_the_automatic_close_still_ends_a_class_an_hour_after(): void
    {
        $club = $this->club();
        $session = $this->classSession($club, null, ['starts_at' => now()->addHour()]);
        $booking = $this->book($club, $session);

        $this->travel(4)->hours();
        $this->asTenant($club, fn () => $this->assertSame(1, app(BookingService::class)->closeFinishedSessions()));
        $this->asTenant($club, function () use ($session, $booking) {
            $this->assertSame(ClassSession::COMPLETED, $session->fresh()->status);
            $this->assertSame(Booking::NO_SHOW, $booking->fresh()->status);
        });
    }

    public function test_today_on_her_screens_is_the_clubs_day_not_the_phones(): void
    {
        $club = $this->club();
        [$trainer] = $this->trainerUser($club, 'trainer');
        [$nutritionist] = $this->trainerUser($club, 'nutritionist');

        // 21:30 UTC on the 5th is 01:30 on the 6th in Muscat: a phone on UTC would still say the 5th.
        $this->travelTo(CarbonImmutable::parse('2026-12-05 21:30:00', 'UTC'));
        $this->actingAs($trainer)->get(route('club.trainer'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('today', '2026-12-06'));
        $this->actingAs($nutritionist)->get(route('club.nutrition.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('today', '2026-12-06'));
    }

    public function test_her_screen_is_her_week_with_what_she_still_has_to_finish(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->trainerUser($club, 'trainer');
        $started = $this->classSession($club, null, ['trainer_id' => $mine->id, 'starts_at' => now()->subMinutes(20)]);
        $tomorrow = $this->classSession($club, null, ['trainer_id' => $mine->id, 'starts_at' => now()->addDay()->setTime(10, 0)]);
        $this->classSession($club, null, ['starts_at' => now()->addDay()->setTime(11, 0)]); // someone else's
        $sub = $this->subscription($club, $this->member($club), $mine, 'training');
        $pt = $this->ptSession($club, $sub, CarbonImmutable::now()->addDays(2)->setTime(9, 0));

        $this->actingAs($user)->get(route('club.trainer'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gym/TrainerPanel/Index')
            ->has('sessions', 2)
            ->where('sessions.1.id', $tomorrow->id)
            ->has('pt', 1)
            ->where('pt.0.id', $pt->id)
            ->has('pending.classes', 1)
            ->where('pending.classes.0.id', $started->id)
            ->has('pending.pt', 0));
    }

    public function test_the_nutritionist_closes_her_own_follow_ups_and_no_one_elses(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->trainerUser($club, 'nutritionist');
        $colleague = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));
        $own = $this->subscription($club, $this->member($club), $mine, 'nutrition');
        $theirs = $this->subscription($club, $this->member($club), $colleague, 'nutrition');
        $ownSession = $this->ptSession($club, $own, CarbonImmutable::now()->addHour());
        $theirSession = $this->ptSession($club, $theirs, CarbonImmutable::now()->addHour());

        // Before its time: refused (an early close needs pt.close_early).
        $this->actingAs($user)->post(route('club.pt.close', $ownSession), ['status' => 'completed'])->assertSessionHasErrors();

        $this->travel(70)->minutes();
        $this->actingAs($user)->get(route('club.nutrition.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('appointments', 1)
            ->where('appointments.0.id', $ownSession->id)
            ->where('appointments.0.started', true));
        $this->actingAs($user)->get(route('club.nutrition.show', $own->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_close', true)->where('sessions.0.started', true));

        $this->actingAs($user)->post(route('club.pt.close', $ownSession), ['status' => 'completed'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('club.pt.close', $theirSession), ['status' => 'completed'])->assertForbidden();

        $this->asTenant($club, function () use ($ownSession, $theirSession, $own) {
            $this->assertSame(PtSession::COMPLETED, $ownSession->fresh()->status);
            $this->assertSame(PtSession::SCHEDULED, $theirSession->fresh()->status);
            $this->assertSame(1, (int) $own->fresh()->sessions_used);
        });

        // Still no class attendance and no other screens.
        $this->actingAs($user)->get(route('club.sessions.index'))->assertForbidden();
        $this->actingAs($user)->get(route('club.trainer'))->assertForbidden();
    }

    /** @return array{User, Trainer} */
    private function trainerUser(Tenant $club, string $role): array
    {
        $user = $this->staff($club, $role);

        return [$user, $this->asTenant($club, fn () => Trainer::create(['name' => 'المدربة '.$user->id, 'user_id' => $user->id]))];
    }

    private function book(Tenant $club, ClassSession $session): Booking
    {
        return $this->asTenant($club, function () use ($club, $session) {
            $member = $this->member($club);
            $this->activeMembership($club, $member);

            return app(BookingService::class)->book($member, $session);
        });
    }

    private function ptSession(Tenant $club, PtSubscription $subscription, CarbonImmutable $startsAt): PtSession
    {
        return $this->asTenant($club, fn () => PtSession::create([
            'pt_subscription_id' => $subscription->id, 'trainer_id' => $subscription->trainer_id, 'member_id' => $subscription->member_id,
            'starts_at' => $startsAt, 'ends_at' => $startsAt->addHour(), 'status' => PtSession::SCHEDULED,
        ]));
    }

    private function subscription(Tenant $club, Member $member, Trainer $trainer, string $service): PtSubscription
    {
        return $this->asTenant($club, function () use ($member, $trainer, $service) {
            $package = PtPackage::create(['name' => "{$service} package", 'service' => $service, 'sessions_count' => 4, 'price' => 40, 'validity_days' => 30]);
            $subscription = app(PtService::class)->sell($member, $package, $trainer);
            app(PaymentService::class)->record($subscription->invoice()->first(), $subscription->price, 'cash');

            return $subscription->fresh();
        });
    }
}
