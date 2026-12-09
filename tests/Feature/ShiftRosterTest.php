<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\ShiftClosure;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Services\Shifts\RosterService;
use App\Modules\Gym\Services\Shifts\ShiftStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsShifts;
use Tests\TestCase;

/**
 * The days generated from the weekly roster (2026-12-09): up to the end of next month, never twice, never touching today
 * or the past, keeping what management changed by hand, following the employee file's status.
 */
class ShiftRosterTest extends TestCase
{
    use BuildsClubs, BuildsShifts, RefreshDatabase;

    private const ALL_WEEK = [0, 1, 2, 3, 4, 5, 6];

    private function roster(): RosterService
    {
        return app(RosterService::class);
    }

    private function d(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'Asia/Muscat');
    }

    /** @return list<string> the employee names on a shift's working rows that date */
    private function namesOn($club, $shift, string $date): array
    {
        return $this->asTenant($club, fn () => ShiftDay::with('employee')->where('shift_id', $shift->id)->whereDate('date', $date)
            ->where('status', ShiftDay::WORK)->get()->pluck('employee.name')->sort()->values()->all());
    }

    public function test_generation_creates_one_row_per_pattern_day_until_the_end_of_next_month(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'صباحي', '08:00', '12:30');
        $this->onRoster($club, $shift, $this->employee($club, 'رقية'), self::ALL_WEEK);

        $created = $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->roster()->horizonEnd($this->d('2026-12-09'))));

        $this->assertSame(54, $created); // 9–31 December (23) + January (31)
        $this->asTenant($club, function () {
            $this->assertSame('2027-01-31', ShiftDay::max('date'));
            $row = ShiftDay::orderBy('date')->first();
            $this->assertSame(['08:00', '12:30', ShiftDay::WORK, ShiftDay::PATTERN], [substr($row->starts_at, 0, 5), substr($row->ends_at, 0, 5), $row->status, $row->source]);
        });
    }

    public function test_generation_twice_creates_nothing_new(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'صباحي', '08:00', '12:30');
        $this->onRoster($club, $shift, $this->employee($club, 'رقية'), self::ALL_WEEK);

        Artisan::call('gym:shift-days', ['--tenant' => $club->slug]);
        Artisan::call('gym:shift-days', ['--tenant' => $club->slug]);

        $this->assertSame(54, $this->asTenant($club, fn () => ShiftDay::count()));
        $this->assertStringContainsString('created=0', Artisan::output());
    }

    public function test_changing_the_pattern_leaves_today_and_the_past_alone(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'مسائي', '16:00', '20:00');
        $ruqaya = $this->employee($club, 'رقية');
        $amira = $this->employee($club, 'أميرة');
        $this->onRoster($club, $shift, $ruqaya, self::ALL_WEEK);
        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-07'), $this->d('2026-12-20')));

        $owner = $this->owner($club);
        $this->asTenant($club, function () use ($shift, $amira, $owner) {
            foreach (self::ALL_WEEK as $weekday) {
                $this->roster()->setPattern($shift, $weekday, [$amira->id], $this->d('2026-12-10'), $owner);
            }
        });

        $this->assertSame(['رقية'], $this->namesOn($club, $shift, '2026-12-08'));
        $this->assertSame(['رقية'], $this->namesOn($club, $shift, '2026-12-09'));
        $this->assertSame(['أميرة'], $this->namesOn($club, $shift, '2026-12-10'));
        $this->assertSame(['أميرة'], $this->namesOn($club, $shift, '2027-01-31'));
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'shifts.pattern_changed']);
    }

    public function test_a_pattern_change_from_today_still_leaves_today_alone(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'مسائي', '16:00', '20:00');
        $this->onRoster($club, $shift, $this->employee($club, 'رقية'), [3, 4]);
        $amira = $this->employee($club, 'أميرة');
        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-10')));

        $owner = $this->owner($club);
        $this->asTenant($club, fn () => $this->roster()->setPattern($shift, 3, [$amira->id], $this->d('2026-12-09'), $owner));

        $this->assertSame(['رقية'], $this->namesOn($club, $shift, '2026-12-09'));
        $this->assertSame(['أميرة'], $this->namesOn($club, $shift, '2026-12-16'));
    }

    public function test_changing_a_shift_time_reaches_future_pattern_rows_only(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'صباحي', '08:00', '12:30');
        $this->onRoster($club, $shift, $this->employee($club, 'رقية'), self::ALL_WEEK);
        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-08'), $this->d('2026-12-12')));

        $this->asTenant($club, function () use ($shift) {
            $shift->update(['starts_at' => '08:30']);
            $this->roster()->regenerate($this->d('2026-12-09'));
        });

        $this->asTenant($club, function () {
            $this->assertSame('08:00', substr(ShiftDay::whereDate('date', '2026-12-08')->value('starts_at'), 0, 5));
            $this->assertSame('08:00', substr(ShiftDay::whereDate('date', '2026-12-09')->value('starts_at'), 0, 5));
            $this->assertSame('08:30', substr(ShiftDay::whereDate('date', '2026-12-10')->value('starts_at'), 0, 5));
        });
    }

    public function test_future_manual_and_swap_rows_survive_regeneration(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');
        $ruqaya = $this->employee($club, 'رقية');
        $amira = $this->employee($club, 'أميرة');
        $omaima = $this->employee($club, 'أميمة');
        $this->onRoster($club, $shift, $ruqaya, self::ALL_WEEK);
        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-31')));

        // 11 December: Ruqaya swapped out for Amira (her row kept, cancelled, so the roster cannot bring her back).
        $this->asTenant($club, function () use ($ruqaya) {
            ShiftDay::where('employee_id', $ruqaya->id)->whereDate('date', '2026-12-11')->update(['status' => ShiftDay::CANCELLED, 'source' => ShiftDay::SWAP]);
        });
        $this->day($club, $shift, $amira, '2026-12-11', ['source' => ShiftDay::SWAP]);
        // 12 December: Omaima added by hand beside Ruqaya.
        $this->day($club, $shift, $omaima, '2026-12-12', ['source' => ShiftDay::MANUAL]);

        $this->asTenant($club, fn () => $this->roster()->regenerate($this->d('2026-12-09')));

        $this->assertSame(['أميرة'], $this->namesOn($club, $shift, '2026-12-11'));
        $this->assertSame(['أميمة', 'رقية'], $this->namesOn($club, $shift, '2026-12-12'));
    }

    public function test_regeneration_keeps_the_rows_still_wanted_so_pending_requests_keep_their_day(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');
        $this->onRoster($club, $shift, $this->employee($club, 'رقية'), self::ALL_WEEK);
        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-20')));
        $id = $this->asTenant($club, fn () => ShiftDay::whereDate('date', '2026-12-15')->value('id'));

        $this->asTenant($club, function () use ($shift) {
            $shift->update(['ends_at' => '16:30']);
            $this->roster()->regenerate($this->d('2026-12-10'));
        });

        $this->asTenant($club, fn () => $this->assertSame('16:30', substr(ShiftDay::findOrFail($id)->ends_at, 0, 5)));
    }

    public function test_an_employee_on_leave_gets_leave_days_and_back_to_work_when_she_returns(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'صباحي', '08:00', '12:30');
        $ruqaya = $this->employee($club, 'رقية');
        $this->onRoster($club, $shift, $ruqaya, self::ALL_WEEK);
        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-20')));

        $this->asTenant($club, fn () => $ruqaya->update(['status' => 'on_leave']));

        $this->asTenant($club, function () {
            $this->assertSame(ShiftDay::WORK, ShiftDay::whereDate('date', '2026-12-09')->value('status')); // today stays
            $this->assertSame(ShiftDay::LEAVE, ShiftDay::whereDate('date', '2026-12-10')->value('status'));
        });

        $this->asTenant($club, fn () => $ruqaya->update(['status' => 'active']));
        $this->asTenant($club, fn () => $this->assertSame(ShiftDay::WORK, ShiftDay::whereDate('date', '2026-12-10')->value('status')));
    }

    public function test_a_terminated_employee_loses_her_future_days(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'صباحي', '08:00', '12:30');
        $ruqaya = $this->employee($club, 'رقية');
        $this->onRoster($club, $shift, $ruqaya, self::ALL_WEEK);
        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-20')));

        $this->asTenant($club, fn () => $ruqaya->update(['status' => 'terminated']));

        $this->assertSame(['رقية'], $this->namesOn($club, $shift, '2026-12-09'));
        $this->assertSame([], $this->namesOn($club, $shift, '2026-12-10'));
        $this->asTenant($club, function () {
            $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-31'));
            $this->assertSame(0, ShiftDay::whereDate('date', '>', '2026-12-09')->where('status', ShiftDay::WORK)->count());
        });
    }

    public function test_a_rehired_employee_gets_her_future_days_back(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'صباحي', '08:00', '12:30');
        $ruqaya = $this->employee($club, 'رقية');
        $this->onRoster($club, $shift, $ruqaya, self::ALL_WEEK);
        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-20')));

        $this->asTenant($club, fn () => $ruqaya->update(['status' => 'terminated']));
        $this->asTenant($club, fn () => $ruqaya->update(['status' => 'active']));

        $this->assertSame(['رقية'], $this->namesOn($club, $shift, '2026-12-15'));
    }

    public function test_a_closed_day_keeps_its_rows_and_reads_cancelled(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'صباحي', '08:00', '12:30');
        $this->onRoster($club, $shift, $this->employee($club, 'رقية'), self::ALL_WEEK);
        $this->asTenant($club, fn () => ShiftClosure::create(['date' => '2026-12-18', 'shift_id' => null, 'reason' => 'العيد الوطني']));

        $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-20')));

        $this->asTenant($club, function () {
            $day = ShiftDay::whereDate('date', '2026-12-18')->sole();
            $this->assertSame(ShiftDay::WORK, $day->status);
            $this->assertSame('cancelled', app(ShiftStatus::class)->for(collect([$day]))[$day->id]['state']);
        });
    }

    public function test_a_break_shift_and_an_archived_shift_generate_nothing(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $ruqaya = $this->employee($club, 'رقية');
        $this->onRoster($club, $this->shift($club, 'استراحة', '12:30', '13:00', ['kind' => 'break']), $ruqaya, self::ALL_WEEK);
        $this->onRoster($club, $this->shift($club, 'قديمة', '06:00', '07:00', ['archived_at' => now()]), $ruqaya, self::ALL_WEEK);

        $this->assertSame(0, $this->asTenant($club, fn () => $this->roster()->generate($this->d('2026-12-09'), $this->d('2026-12-20'))));
    }

    public function test_the_manual_rows_a_pattern_change_leaves_are_counted(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');
        $this->day($club, $shift, $this->employee($club, 'أميمة'), '2026-12-16', ['source' => ShiftDay::MANUAL]); // a Wednesday
        $this->day($club, $shift, $this->employee($club, 'أميرة'), '2026-12-17', ['source' => ShiftDay::MANUAL]); // a Thursday

        $this->assertSame(1, $this->asTenant($club, fn () => $this->roster()->manualRowsAffected($shift, 3, $this->d('2026-12-10'))));
    }
}
