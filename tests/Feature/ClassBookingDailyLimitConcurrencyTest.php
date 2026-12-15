<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Services\BookingService;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\RunsConcurrently;
use Tests\TestCase;

/**
 * One class a day (2026-12-15), at the same moment, in separate processes on PostgreSQL: two bookings of hers for two
 * classes of the same day — two different class rows, so the class's lock does not order them — leave one. The second
 * waits on the membership covering that day (locked by usableMembership) and reads the first once it has committed.
 */
class ClassBookingDailyLimitConcurrencyTest extends TestCase
{
    use BuildsClubs, RunsConcurrently;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpConcurrency();
    }

    public function test_two_classes_of_the_same_day_booked_at_once_book_one(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $this->activeMembership($club, $member); // unlimited classes: no credit to wait on
        $morning = $this->classSession($club, null, ['starts_at' => now()->addDay()->setTime(10, 0)]);
        $evening = $this->classSession($club, null, ['starts_at' => now()->addDay()->setTime(18, 0)]);
        $book = fn ($session) => $this->asTenant($club, fn () => app(BookingService::class)->book($member->fresh(), $session, 'reception')->id);

        $results = $this->concurrently([
            function (string $dir) use ($book, $morning) {
                self::pauseAfter('insert into "gym_bookings"', $dir, 1.0); // booked, not committed

                return $book($morning);
            },
            function (string $dir) use ($book, $evening) {
                self::waitFor("$dir/inside");

                return $book($evening);
            },
        ]);

        $this->assertTrue($results[0]['ok'], json_encode($results, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($results[1]['ok'], 'two classes booked on one day: '.json_encode($results, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('المسموح حصة واحدة في اليوم', (string) $results[1]['error']);
        $this->asTenant($club, function () use ($evening) {
            $this->assertSame(1, Booking::where('status', Booking::BOOKED)->count());
            $this->assertSame(0, $evening->fresh()->booked_count);
        });
    }
}
