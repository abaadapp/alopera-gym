<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\ShiftClosure;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Services\Shifts\ShiftStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsShifts;
use Tests\TestCase;

/**
 * What each planned day reads from the punches (2026-12-09), and which shifts and hours of a date nobody covers.
 * Lateness beyond the grace counts in full; within it, none.
 */
class ShiftStatusTest extends TestCase
{
    use BuildsClubs, BuildsShifts, RefreshDatabase;

    private function statusOf(Tenant $club, ShiftDay $day): array
    {
        return $this->asTenant($club, fn () => app(ShiftStatus::class)->for(collect([$day->fresh()]))[$day->id]);
    }

    private function grace(Tenant $club, int $late, int $early = 0): void
    {
        $settings = $club->settings ?? [];
        $settings['payroll'] = ['late_grace_minutes' => $late, 'early_leave_grace_minutes' => $early] + ($settings['payroll'] ?? []);
        $club->forceFill(['settings' => $settings])->save();
    }

    public function test_on_time_late_and_left_early(): void
    {
        $club = $this->club();
        $amira = $this->employee($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->punch($club, $amira, '2026-12-10 13:12', '2026-12-10 15:50');
        $this->at('2026-12-10 17:00');

        $status = $this->statusOf($club, $day);

        $this->assertSame(['done', 12, 10, '13:12', '15:50', 158], [$status['state'], $status['late'], $status['early'], $status['in'], $status['out'], $status['worked_minutes']]);
    }

    public function test_lateness_within_the_grace_is_zero_and_beyond_it_counts_in_full(): void
    {
        $club = $this->club();
        $this->grace($club, 10);
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');
        $amira = $this->employee($club, 'أميرة');
        $omaima = $this->employee($club, 'أميمة');
        $inGrace = $this->day($club, $shift, $amira, '2026-12-10');
        $beyond = $this->day($club, $shift, $omaima, '2026-12-10');
        $this->punch($club, $amira, '2026-12-10 13:08', '2026-12-10 16:00');
        $this->punch($club, $omaima, '2026-12-10 13:12', '2026-12-10 16:00');
        $this->at('2026-12-10 17:00');

        $this->assertSame(0, $this->statusOf($club, $inGrace)['late']);
        $this->assertSame(12, $this->statusOf($club, $beyond)['late']);
    }

    public function test_upcoming_then_not_in_yet_then_absent_only_after_the_shift_ends(): void
    {
        $club = $this->club();
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $this->employee($club, 'أميرة'), '2026-12-10');

        $this->at('2026-12-10 12:00');
        $this->assertSame('upcoming', $this->statusOf($club, $day)['state']);
        $this->at('2026-12-10 14:00');
        $this->assertSame('not_in_yet', $this->statusOf($club, $day)['state']);
        $this->at('2026-12-10 16:01');
        $this->assertSame('absent', $this->statusOf($club, $day)['state']);
    }

    public function test_on_shift_while_she_is_in(): void
    {
        $club = $this->club();
        $amira = $this->employee($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->punch($club, $amira, '2026-12-10 12:55');
        $this->at('2026-12-10 14:00');

        $status = $this->statusOf($club, $day);

        $this->assertSame(['on_shift', 0, '12:55', null], [$status['state'], $status['late'], $status['in'], $status['out']]);
    }

    public function test_leave_and_cancelled_and_a_closed_shift_are_never_absent(): void
    {
        $club = $this->club();
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');
        $leave = $this->day($club, $shift, $this->employee($club, 'أميرة'), '2026-12-10', ['status' => ShiftDay::LEAVE]);
        $cancelled = $this->day($club, $shift, $this->employee($club, 'أميمة'), '2026-12-10', ['status' => ShiftDay::CANCELLED]);
        $closed = $this->day($club, $shift, $this->employee($club, 'رقية'), '2026-12-11');
        $this->asTenant($club, fn () => ShiftClosure::create(['date' => '2026-12-11', 'shift_id' => $shift->id, 'reason' => 'صيانة']));
        $this->at('2026-12-12 10:00');

        $this->assertSame('leave', $this->statusOf($club, $leave)['state']);
        $this->assertSame('cancelled', $this->statusOf($club, $cancelled)['state']);
        $this->assertSame('cancelled', $this->statusOf($club, $closed)['state']);
    }

    public function test_one_punch_covers_two_back_to_back_shifts(): void
    {
        $club = $this->club();
        $ruqaya = $this->employee($club, 'رقية');
        $morning = $this->day($club, $this->shift($club, 'صباحي', '08:00', '12:30'), $ruqaya, '2026-12-10');
        $noon = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $ruqaya, '2026-12-10');
        $this->punch($club, $ruqaya, '2026-12-10 07:58', '2026-12-10 16:02');
        $this->at('2026-12-10 17:00');

        foreach ([$morning, $noon] as $day) {
            $status = $this->statusOf($club, $day);
            $this->assertSame(['done', 0, 0], [$status['state'], $status['late'], $status['early']]);
        }
    }

    public function test_an_open_punch_after_the_end_is_no_checkout(): void
    {
        $club = $this->club();
        $amira = $this->employee($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->punch($club, $amira, '2026-12-10 13:00');
        $this->at('2026-12-10 17:00');

        $this->assertSame('no_checkout', $this->statusOf($club, $day)['state']);
    }

    public function test_a_punch_three_hours_early_does_not_match(): void
    {
        $club = $this->club();
        $amira = $this->employee($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->punch($club, $amira, '2026-12-10 09:00', '2026-12-10 10:00');
        $this->at('2026-12-10 17:00');

        $this->assertSame('absent', $this->statusOf($club, $day)['state']);
    }

    public function test_coverage_ignores_a_shift_nobody_is_on_that_weekday(): void
    {
        $club = $this->club();
        $shift = $this->shift($club, 'مسائي', '16:00', '20:00');
        $this->onRoster($club, $shift, $this->employee($club, 'أميمة'), [0, 1, 2, 3, 4]); // not Friday (5)

        $friday = $this->coverage($club, '2026-12-11');
        $thursday = $this->coverage($club, '2026-12-10');

        $this->assertSame([], $friday['required']);
        $this->assertSame([], $friday['uncovered']);
        $this->assertSame([$shift->id], $thursday['uncovered']); // wanted, and no day row: nobody covers it
    }

    public function test_coverage_closure_suppresses_uncovered(): void
    {
        $club = $this->club();
        $shift = $this->shift($club, 'مسائي', '16:00', '20:00');
        $this->onRoster($club, $shift, $this->employee($club, 'أميمة'), [4]);
        $this->asTenant($club, fn () => ShiftClosure::create(['date' => '2026-12-10', 'shift_id' => $shift->id, 'reason' => 'لا حاجة']));
        $this->asTenant($club, fn () => ShiftClosure::create(['date' => '2026-12-17', 'shift_id' => null, 'reason' => 'العيد الوطني']));

        $this->assertSame([], $this->coverage($club, '2026-12-10')['uncovered']);
        $closed = $this->coverage($club, '2026-12-17');
        $this->assertTrue($closed['closed']);
        $this->assertSame([], $closed['uncovered']);
    }

    public function test_coverage_reports_the_half_hour_gap_and_a_break_fills_it(): void
    {
        $club = $this->club();
        $ruqaya = $this->employee($club, 'رقية');
        $amira = $this->employee($club, 'أميرة');
        $morning = $this->shift($club, 'صباحي', '08:00', '12:30');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $this->onRoster($club, $morning, $ruqaya, [4]);
        $this->onRoster($club, $noon, $amira, [4]);
        $this->day($club, $morning, $ruqaya, '2026-12-10');
        $this->day($club, $noon, $amira, '2026-12-10');

        $this->assertSame([['from' => '12:30', 'to' => '13:00']], $this->coverage($club, '2026-12-10')['gaps']);

        $break = $this->shift($club, 'استراحة', '12:30', '13:00', ['kind' => 'break']);
        $coverage = $this->coverage($club, '2026-12-10');
        $this->assertSame([], $coverage['gaps']);
        $this->assertSame([$break->id], $coverage['breaks']);
    }

    public function test_an_old_open_punch_does_not_cover_later_days(): void
    {
        $club = $this->club();
        $ruqaya = $this->employee($club, 'رقية');
        $this->punch($club, $ruqaya, '2026-12-09 16:00'); // forgot to punch out yesterday
        $day = $this->day($club, $this->shift($club, 'صباحي', '08:00', '12:30'), $ruqaya, '2026-12-10');
        $this->at('2026-12-10 13:00');

        $this->assertSame('absent', $this->statusOf($club, $day)['state']);
    }

    public function test_split_punches_on_back_to_back_shifts_keep_each_shifts_own_lateness_and_early_leave(): void
    {
        $club = $this->club();
        $ruqaya = $this->employee($club, 'رقية');
        $morning = $this->day($club, $this->shift($club, 'صباحي', '08:00', '12:30'), $ruqaya, '2026-12-10');
        $noon = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $ruqaya, '2026-12-10');
        $this->punch($club, $ruqaya, '2026-12-10 07:58', '2026-12-10 12:00');
        $this->punch($club, $ruqaya, '2026-12-10 13:20', '2026-12-10 16:00');
        $this->at('2026-12-10 17:00');

        $this->assertEquals(['in' => '07:58', 'out' => '12:00', 'early' => 30], array_intersect_key($this->statusOf($club, $morning), ['in' => 1, 'out' => 1, 'early' => 1]));
        $this->assertEquals(['in' => '13:20', 'late' => 20], array_intersect_key($this->statusOf($club, $noon), ['in' => 1, 'late' => 1]));
    }

    public function test_a_closed_club_day_has_no_gaps(): void
    {
        $club = $this->club();
        $ruqaya = $this->employee($club, 'رقية');
        $morning = $this->shift($club, 'صباحي', '08:00', '12:30');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $this->day($club, $morning, $ruqaya, '2026-12-18');
        $this->day($club, $noon, $ruqaya, '2026-12-18');
        $this->asTenant($club, fn () => ShiftClosure::create(['date' => '2026-12-18', 'shift_id' => null, 'reason' => 'العيد الوطني']));

        $this->assertSame([], $this->coverage($club, '2026-12-18')['gaps']);
    }

    private function coverage(Tenant $club, string $date): array
    {
        return $this->asTenant($club, function () use ($date) {
            $day = CarbonImmutable::parse($date, 'Asia/Muscat');

            return app(ShiftStatus::class)->coverage($day, ShiftDay::whereDate('date', $date)->get());
        });
    }
}
