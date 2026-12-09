<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * CLS-06: the class screens read the club's clock (Asia/Muscat) from the server, as the trainer panel does, not the
 * device's: at 01:30 in Muscat it is already the next day there while still the evening before in UTC.
 */
class SessionScreensClubClockTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_the_week_screen_gets_the_clubs_today_and_a_class_the_clubs_now(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 01:30:00', 'Asia/Muscat'));
        $club = $this->club();
        $owner = $this->owner($club);
        $class = $this->classSession($club);

        $this->actingAs($owner)->get(route('club.sessions.index'))
            ->assertInertia(fn ($page) => $page->where('today', '2026-12-10'));
        $this->actingAs($owner)->get(route('club.sessions.show', $class))
            ->assertInertia(fn ($page) => $page->where('now', '2026-12-10 01:30:00'));
    }
}
