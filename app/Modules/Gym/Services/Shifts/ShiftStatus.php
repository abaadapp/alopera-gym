<?php

namespace App\Modules\Gym\Services\Shifts;

use App\Core\Tenancy\TenantContext;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftClosure;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftPattern;
use App\Modules\Gym\Models\StaffAttendance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How each planned day reads against the punches (2026-12-09), worked out when shown, never stored: punching stays as it
 * is (gym_staff_attendances). A punch belongs to a day when it overlaps the shift widened by MARGIN_MINUTES each side (a
 * technical match, not a policy); the earliest in and the latest out are hers that day. Lateness and early leave count
 * in full once beyond the club's grace minutes (0 until management sets them), and change nothing in the payroll.
 */
final class ShiftStatus
{
    public const MARGIN_MINUTES = 120;

    public const STATES = ['upcoming', 'not_in_yet', 'on_shift', 'done', 'no_checkout', 'absent', 'leave', 'cancelled'];

    public function __construct(private readonly TenantContext $tenants) {}

    /**
     * @param  Collection<int, ShiftDay>  $days
     * @return array<int, array{state: string, late: int, early: int, in: ?string, out: ?string, worked_minutes: int}>
     */
    public function for(Collection $days, ?CarbonImmutable $now = null): array
    {
        if ($days->isEmpty()) {
            return [];
        }
        $now ??= CarbonImmutable::now();
        [$lateGrace, $earlyGrace] = $this->grace();
        $margin = self::MARGIN_MINUTES;

        $from = $days->map(fn (ShiftDay $d) => $d->plannedStart())->min()->subMinutes($margin);
        $to = $days->map(fn (ShiftDay $d) => $d->plannedEnd())->max()->addMinutes($margin);
        $punches = StaffAttendance::whereIn('employee_id', $days->pluck('employee_id')->unique())
            ->where('clock_in_at', '<', $to)
            // A punch left open counts only from its own window: a forgotten checkout days ago covers nothing now.
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('clock_out_at')->where('clock_in_at', '>=', $from))->orWhere('clock_out_at', '>', $from))
            ->get(['employee_id', 'clock_in_at', 'clock_out_at'])->groupBy('employee_id');
        $closures = ShiftClosure::whereIn('date', $days->map(fn (ShiftDay $d) => $d->date->toDateString())->unique()->values())->get();

        $out = [];
        foreach ($days as $day) {
            $out[$day->id] = $this->one($day, $punches->get($day->employee_id, collect()), $closures, $now, $lateGrace, $earlyGrace);
        }

        return $out;
    }

    /**
     * Which shifts a date needs and who covers them: a work shift is required when the weekly roster puts someone in it
     * that weekday and it is not closed; uncovered when no working row is left in it; the gaps are the hours between the
     * day's first start and last end that no running shift or break covers.
     *
     * @param  Collection<int, ShiftDay>  $days  the date's rows
     * @return array{required: list<int>, uncovered: list<int>, gaps: list<array{from: string, to: string}>, breaks: list<int>, closed: bool}
     */
    public function coverage(CarbonImmutable $date, Collection $days): array
    {
        $closures = ShiftClosure::whereDate('date', $date->toDateString())->get();
        $closed = $closures->contains(fn (ShiftClosure $c) => $c->shift_id === null);
        $shifts = Shift::active()->get()->keyBy('id');

        $required = $closed ? collect() : ShiftPattern::onDate($date)->whereIn('shift_id', $shifts->where('kind', Shift::WORK)->keys())
            ->distinct()->pluck('shift_id')
            ->reject(fn ($id) => $closures->contains('shift_id', $id))->map(fn ($id) => (int) $id)->sort()->values();
        $working = $days->where('status', ShiftDay::WORK)->pluck('shift_id')->map(fn ($id) => (int) $id)->unique();
        $uncovered = $required->diff($working)->values();
        $running = $required->merge($working)->unique()->filter(fn ($id) => $shifts->has($id))->values();

        $gaps = [];
        $breaks = [];
        // A closed club day warns of nothing.
        if ($running->isNotEmpty() && ! $closed) {
            $span = [
                $running->map(fn ($id) => self::minutes($shifts[$id]->starts_at))->min(),
                $running->map(fn ($id) => self::minutes($shifts[$id]->ends_at))->max(),
            ];
            $breakShifts = $shifts->where('kind', Shift::BREAK)
                ->filter(fn (Shift $b) => self::minutes($b->starts_at) < $span[1] && self::minutes($b->ends_at) > $span[0]);
            $breaks = $breakShifts->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();

            $covered = $running->map(fn ($id) => [self::minutes($shifts[$id]->starts_at), self::minutes($shifts[$id]->ends_at)])
                ->merge($breakShifts->map(fn (Shift $b) => [self::minutes($b->starts_at), self::minutes($b->ends_at)])->values())
                ->sortBy(fn ($i) => $i[0])->values();
            $cursor = $span[0];
            foreach ($covered as [$start, $end]) {
                if ($start > $cursor) {
                    $gaps[] = ['from' => self::clock($cursor), 'to' => self::clock(min($start, $span[1]))];
                }
                $cursor = max($cursor, $end);
            }
        }

        return ['required' => $required->all(), 'uncovered' => $uncovered->all(), 'gaps' => $gaps, 'breaks' => $breaks, 'closed' => $closed];
    }

    /** @return array{state: string, late: int, early: int, in: ?string, out: ?string, worked_minutes: int} */
    private function one(ShiftDay $day, Collection $punches, Collection $closures, CarbonImmutable $now, int $lateGrace, int $earlyGrace): array
    {
        $blank = ['late' => 0, 'early' => 0, 'in' => null, 'out' => null, 'worked_minutes' => 0];
        $date = $day->date->toDateString();
        $closed = $closures->contains(fn (ShiftClosure $c) => $c->date->toDateString() === $date && ($c->shift_id === null || $c->shift_id === $day->shift_id));
        if ($day->status === ShiftDay::CANCELLED || $closed) {
            return ['state' => 'cancelled'] + $blank;
        }
        if ($day->status === ShiftDay::LEAVE) {
            return ['state' => 'leave'] + $blank;
        }

        $start = $day->plannedStart();
        $end = $day->plannedEnd();
        $windowStart = $start->subMinutes(self::MARGIN_MINUTES);
        $windowEnd = $end->addMinutes(self::MARGIN_MINUTES);
        $matching = $punches->filter(fn (StaffAttendance $p) => $p->clock_in_at->lessThan($windowEnd)
            && ($p->clock_out_at ? $p->clock_out_at->greaterThan($windowStart) : $p->clock_in_at->greaterThanOrEqualTo($windowStart)));

        if ($matching->isEmpty()) {
            $state = $now->lessThan($start) ? 'upcoming' : ($now->lessThan($end) ? 'not_in_yet' : 'absent');

            return ['state' => $state] + $blank;
        }

        // Her arrival is the first punch still running at the planned start or after it; her leaving the last punch begun
        // before the planned end: a punch that ended before this shift began (her morning shift) does not hide this
        // shift's lateness, nor does one begun after it ended (her afternoon) hide an early leave.
        $arriving = $matching->filter(fn (StaffAttendance $p) => ($p->clock_out_at ?? $now)->greaterThan($start));
        $leaving = $matching->filter(fn (StaffAttendance $p) => $p->clock_in_at->lessThan($end));
        $arriving = $arriving->isEmpty() ? $matching : $arriving;
        $leaving = $leaving->isEmpty() ? $matching : $leaving;
        $in = CarbonImmutable::instance($arriving->min('clock_in_at'));
        $open = $leaving->contains(fn (StaffAttendance $p) => $p->clock_out_at === null);
        $out = $open ? null : CarbonImmutable::instance($leaving->max('clock_out_at'));
        $state = $open ? ($now->lessThan($end) ? 'on_shift' : 'no_checkout') : 'done';

        $late = self::wholeMinutes($start, $in);
        $early = $out ? self::wholeMinutes($out, $end) : 0;

        return [
            'state' => $state,
            'late' => $late > $lateGrace ? $late : 0,
            'early' => $early > $earlyGrace ? $early : 0,
            'in' => $in->setTimezone(Shift::zone())->format('H:i'),
            'out' => $out?->setTimezone(Shift::zone())->format('H:i'),
            'worked_minutes' => (int) $matching->filter(fn ($p) => $p->clock_out_at)->sum(fn ($p) => self::wholeMinutes($p->clock_in_at, $p->clock_out_at)),
        ];
    }

    /** @return array{0: int, 1: int} the late and early-leave grace, in minutes */
    private function grace(): array
    {
        $settings = $this->tenants->require()->settings['payroll'] ?? [];

        return [(int) ($settings['late_grace_minutes'] ?? 0), (int) ($settings['early_leave_grace_minutes'] ?? 0)];
    }

    /** Whole minutes from $a to $b when $b is later, else 0. */
    private static function wholeMinutes($a, $b): int
    {
        return max(0, intdiv($b->getTimestamp() - $a->getTimestamp(), 60));
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }

    private static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
