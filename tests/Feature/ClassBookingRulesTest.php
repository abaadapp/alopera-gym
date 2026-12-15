<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Services\BookingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The owner's class booking rules (2026-12-15), by the club's clock (Asia/Muscat): a class opens for members at 06:00 on
 * its own day (the desk may book earlier); one class a day per member, a cancelled booking not counting; she cancels
 * until the class starts and may book again; a class that has ended leaves the booking lists, its record kept.
 */
class ClassBookingRulesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const NOT_OPEN = 'يُفتح حجز الحصة الساعة 6 صباحًا من يوم الحصة.';

    private const DAILY = 'لدى المشترك حصة محجوزة في هذا اليوم؛ المسموح حصة واحدة في اليوم.';

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Muscat'));
    }

    private function muscat(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Asia/Muscat');
    }

    /** @return array{0: Tenant, 1: Member} */
    private function clubAndMember(array $plan = []): array
    {
        $club = $this->club();
        $member = $this->member($club, ['password' => 'secret123']);
        $this->activeMembership($club, $member, $this->plan($club, $plan));

        return [$club, $member];
    }

    private function portalBook(Tenant $club, Member $member, ClassSession $session)
    {
        return $this->actingAs($member, 'member')->post(route('portal.classes.book', ['club' => $club->slug, 'session' => $session->id]));
    }

    private function assertRule(string $rule, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected business rule {$rule}");
        } catch (BusinessRuleException $e) {
            $this->assertSame($rule, $e->rule, $e->getMessage());
        }
    }

    public function test_a_class_opens_for_members_at_six_on_its_own_day_and_the_desk_may_book_earlier(): void
    {
        $this->at('2026-12-19 20:00:00');
        [$club, $member] = $this->clubAndMember();
        $other = $this->member($club);
        $this->activeMembership($club, $other);
        $class = $this->classSession($club, null, ['starts_at' => $this->muscat('2026-12-20 18:00')]);
        $classes = route('portal.classes', ['club' => $club->slug]);

        // The evening before, and at 05:59 on the day: visible, not bookable, with the time it opens.
        foreach (['2026-12-19 20:00:00', '2026-12-20 05:59:00', '2026-12-20 05:59:59'] as $time) {
            $this->at($time);
            $this->portalBook($club, $member, $class)->assertSessionHasErrors(['booking' => self::NOT_OPEN]);
            $this->actingAs($member, 'member')->get($classes)->assertOk()->assertInertia(fn ($page) => $page
                ->has('sessions', 1)->where('sessions.0.id', $class->id)
                ->where('sessions.0.is_open', false)->where('sessions.0.opens_at', '2026-12-20 06:00'));
        }
        $this->assertSame(0, $this->asTenant($club, fn () => Booking::count()));
        // In English on the English portal.
        $english = str_replace('/c/'.$club->slug.'/', '/c/'.$club->slug.'/en/', parse_url(route('portal.classes.book', ['club' => $club->slug, 'session' => $class->id]), PHP_URL_PATH));
        $this->actingAs($member, 'member')->post($english)->assertSessionHasErrors(['booking' => 'Booking for a class opens at 6 am on the day of the class.']);

        // The desk (bookings.manage) books before it opens, as it books past the booking window.
        $this->actingAs($this->staff($club, 'reception'))->post(route('club.bookings.store', $class), ['member_id' => $other->id])->assertSessionHasNoErrors();

        // 06:00 sharp: open.
        $this->at('2026-12-20 06:00:00');
        $this->actingAs($member, 'member')->get($classes)->assertInertia(fn ($page) => $page->where('sessions.0.is_open', true));
        $this->portalBook($club, $member, $class)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->asTenant($club, fn () => $class->fresh()->booked_count));
    }

    public function test_a_class_at_or_before_six_opens_at_midnight_of_its_day(): void
    {
        $this->at('2026-12-19 23:59:00');
        [$club, $member] = $this->clubAndMember();
        $early = $this->classSession($club, null, ['starts_at' => $this->muscat('2026-12-20 05:30')]);

        $this->portalBook($club, $member, $early)->assertSessionHasErrors(['booking' => self::NOT_OPEN]);
        $this->at('2026-12-20 00:00:00');
        $this->portalBook($club, $member, $early)->assertSessionHasNoErrors();
    }

    public function test_one_class_a_day_by_the_clubs_day_from_the_portal_and_the_desk(): void
    {
        $this->at('2026-12-20 01:00:00');
        [$club, $member] = $this->clubAndMember();
        $owner = $this->owner($club);
        // 02:00 in Muscat is still the 19th in UTC: the same club day as the evening class all the same.
        $night = $this->classSession($club, null, ['starts_at' => $this->muscat('2026-12-20 02:00')]);
        $evening = $this->classSession($club, null, ['starts_at' => $this->muscat('2026-12-20 18:00')]);
        $tomorrow = $this->classSession($club, null, ['starts_at' => $this->muscat('2026-12-21 09:00')]);

        $this->portalBook($club, $member, $night)->assertSessionHasNoErrors();

        $this->at('2026-12-20 06:00:00');
        $this->portalBook($club, $member, $evening)->assertSessionHasErrors(['booking' => self::DAILY]);
        $this->actingAs($owner)->post(route('club.bookings.store', $evening), ['member_id' => $member->id])->assertSessionHasErrors(['booking' => self::DAILY]);
        $this->actingAs($member, 'member')->get(route('portal.classes', ['club' => $club->slug]))->assertInertia(fn ($page) => $page
            ->where('sessions.0.id', $evening->id)->where('sessions.0.day_taken', true)
            ->where('sessions.1.id', $tomorrow->id)->where('sessions.1.day_taken', false));

        // The night class still counts for its day once it has ended; another day is another class.
        $this->at('2026-12-21 06:00:00');
        $this->portalBook($club, $member, $tomorrow)->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($member, $night) {
            $this->assertSame(2, Booking::where('member_id', $member->id)->where('status', Booking::BOOKED)->count());
            $this->assertSame(1, $night->fresh()->booked_count);
        });
    }

    public function test_she_cancels_until_the_class_starts_frees_the_seat_and_books_again(): void
    {
        $this->at('2026-12-20 06:00:00');
        [$club, $member] = $this->clubAndMember(['sessions_limit' => 8]);
        $club->update(['settings' => array_merge($club->settings ?? [], ['booking_cancel_cutoff_hours' => 3])]);
        $club = $club->fresh();
        $morning = $this->classSession($club, null, ['starts_at' => $this->muscat('2026-12-20 10:00'), 'capacity' => 1]);
        $evening = $this->classSession($club, null, ['starts_at' => $this->muscat('2026-12-20 18:00')]);
        $service = app(BookingService::class);
        $membership = fn () => $this->asTenant($club, fn () => $member->memberships()->firstOrFail()->fresh());

        $this->portalBook($club, $member, $morning)->assertSessionHasNoErrors();
        $this->assertSame(1, $membership()->sessions_used);
        $first = $this->asTenant($club, fn () => Booking::where('class_session_id', $morning->id)->firstOrFail());

        // Before the cutoff: the seat and the class on her plan come back; she books again — the other class of the
        // day (the cancelled one does not count), then this one again, after cancelling that one.
        $this->at('2026-12-20 06:30:00');
        $this->actingAs($member, 'member')->post(route('portal.bookings.cancel', ['club' => $club->slug, 'booking' => $first->id]))->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($morning, $first) {
            $this->assertSame(0, $morning->fresh()->booked_count);
            $this->assertSame(Booking::CANCELLED, $first->fresh()->status);
        });
        $this->assertSame(0, $membership()->sessions_used);
        $this->portalBook($club, $member, $evening)->assertSessionHasNoErrors();
        $this->portalBook($club, $member, $morning)->assertSessionHasErrors(['booking' => self::DAILY]);
        $evenBooking = $this->asTenant($club, fn () => Booking::where('class_session_id', $evening->id)->where('status', Booking::BOOKED)->firstOrFail());
        $this->asTenant($club, fn () => $service->cancel($evenBooking, false));
        $this->portalBook($club, $member, $morning)->assertSessionHasNoErrors();
        $this->assertSame(1, $membership()->sessions_used);
        $again = $this->asTenant($club, fn () => Booking::where('class_session_id', $morning->id)->where('status', Booking::BOOKED)->firstOrFail());

        // Inside the cutoff (09:30 for a class at 10:00): she may still cancel and the seat is freed, but the class
        // stays counted on her plan.
        $this->at('2026-12-20 09:30:00');
        $this->asTenant($club, fn () => $service->cancel($again, false));
        $this->asTenant($club, function () use ($morning, $again) {
            $this->assertSame(0, $morning->fresh()->booked_count);
            $this->assertSame(Booking::CANCELLED, $again->fresh()->status);
        });
        $this->assertSame(1, $membership()->sessions_used);

        // Once the class has started she cannot cancel; the desk still can.
        $this->portalBook($club, $member, $morning)->assertSessionHasNoErrors();
        $last = $this->asTenant($club, fn () => Booking::where('class_session_id', $morning->id)->where('status', Booking::BOOKED)->firstOrFail());
        $this->at('2026-12-20 10:00:00');
        $this->asTenant($club, fn () => $this->assertRule('booking.started', fn () => $service->cancel($last, false)));
        $this->asTenant($club, fn () => $service->cancel($last, true));
        $this->assertSame(Booking::CANCELLED, $this->asTenant($club, fn () => $last->fresh()->status));
    }

    public function test_a_class_that_has_ended_leaves_the_lists_and_its_record_stays(): void
    {
        $this->at('2026-12-20 06:00:00');
        [$club, $member] = $this->clubAndMember();
        $class = $this->classSession($club, null, ['starts_at' => $this->muscat('2026-12-20 07:00'), 'minutes' => 60]);
        $this->portalBook($club, $member, $class)->assertSessionHasNoErrors();
        $classes = route('portal.classes', ['club' => $club->slug]);
        $dashboard = route('portal.dashboard', ['club' => $club->slug]);
        $schedule = route('site.schedule', ['club' => $club->slug]);

        // Under way: still listed, booked, no longer bookable or cancellable.
        $this->at('2026-12-20 07:30:00');
        $this->actingAs($member, 'member')->get($classes)->assertInertia(fn ($page) => $page
            ->has('sessions', 1)->where('sessions.0.started', true)->whereNot('sessions.0.booking_id', null)
            ->has('bookings', 1)->where('bookings.0.starts_at', '2026-12-20 07:00'));
        $this->actingAs($member, 'member')->get($dashboard)->assertInertia(fn ($page) => $page->has('upcoming', 1));

        // Ended: gone from the class list, «حجوزاتي», the dashboard and the public schedule.
        $this->at('2026-12-20 08:00:01');
        $this->actingAs($member, 'member')->get($classes)->assertInertia(fn ($page) => $page->has('sessions', 0)->has('bookings', 0));
        $this->actingAs($member, 'member')->get($dashboard)->assertInertia(fn ($page) => $page->has('upcoming', 0));
        $this->get($schedule)->assertInertia(fn ($page) => $page->has('sessions', 0));

        // The record is kept, for the staff's class page and the reports.
        $this->asTenant($club, function () use ($class, $member) {
            $this->assertSame(1, Booking::where('class_session_id', $class->id)->where('member_id', $member->id)->count());
            $this->assertSame(1, $class->fresh()->booked_count);
        });
        $this->actingAs($this->owner($club))->get(route('club.sessions.show', $class))->assertOk()
            ->assertInertia(fn ($page) => $page->has('bookings', 1));
    }
}
