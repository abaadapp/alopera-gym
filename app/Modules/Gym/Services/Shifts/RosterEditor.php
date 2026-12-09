<?php

namespace App\Modules\Gym\Services\Shifts;

use App\Core\Audit\AuditLogger;
use App\Core\Notifications\StaffNotifier;
use App\Models\User;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftClosure;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What management changes in the roster directly, without a request (2026-12-09): who is on a shift on a date, a day's
 * status or times, a swap of two cells, a shift or the whole club closed on a date. A day before today changes only
 * with a written reason. A row someone leaves is kept, cancelled (the roster cannot bring her back on regeneration).
 * Each change is audited and the employee whose day it is hears of it in her bell.
 */
final class RosterEditor
{
    public function __construct(private readonly AuditLogger $audit, private readonly StaffNotifier $notifier) {}

    /** @return array{day: ShiftDay, warnings: list<string>} */
    public function assign(Shift $shift, CarbonImmutable $date, int $employeeId, ?string $reason, User $by): array
    {
        $this->reasonForPast($date, $reason);
        $employee = Employee::findOrFail($employeeId);

        $day = DB::transaction(function () use ($shift, $date, $employee, $reason, $by) {
            $day = ShiftDay::where('shift_id', $shift->id)->where('employee_id', $employee->id)->whereDate('date', $date->toDateString())->lockForUpdate()->first();
            $values = ['status' => ShiftDay::WORK, 'source' => ShiftDay::MANUAL, 'note' => $reason, 'changed_by' => $by->id];
            if ($day) {
                $day->update($values);
            } else {
                $day = ShiftDay::create($values + [
                    'date' => $date->toDateString(), 'shift_id' => $shift->id, 'employee_id' => $employee->id, 'branch_id' => $shift->branch_id,
                    'starts_at' => $shift->starts_at, 'ends_at' => $shift->ends_at,
                ]);
            }
            $this->audit->log('shifts.day_changed', $day, ['change' => 'assigned', 'employee' => $employee->name, 'shift' => $shift->name, 'date' => $date->toDateString(), 'reason' => $reason]);

            return $day;
        });

        $this->tell($day, 'أُضيف لك دوام');

        return ['day' => $day, 'warnings' => $this->overlaps($day)];
    }

    /** @param  array{status?: string, starts_at?: string, ends_at?: string, note?: ?string}  $change */
    public function update(ShiftDay $day, array $change, ?string $reason, User $by): ShiftDay
    {
        $this->reasonForPast($day->date, $reason);
        $starts = $change['starts_at'] ?? Shift::hm($day->starts_at);
        $ends = $change['ends_at'] ?? Shift::hm($day->ends_at);
        if ($ends <= $starts) {
            throw ValidationException::withMessages(['ends_at' => 'نهاية الدوام يجب أن تكون بعد بدايته.']);
        }

        $before = $day->only(['status', 'starts_at', 'ends_at', 'note']);
        $day->fill(array_filter($change, fn ($v) => $v !== null) + ['changed_by' => $by->id]);
        if (array_key_exists('note', $change) || $reason) {
            $day->note = trim(implode(' — ', array_filter([$change['note'] ?? null, $reason])) ?: '') ?: null;
        }
        if ($day->source === ShiftDay::PATTERN) {
            $day->source = ShiftDay::MANUAL;
        }
        $day->save();
        $this->audit->log('shifts.day_changed', $day, ['change' => 'updated', 'employee' => $day->employee?->name, 'shift' => $day->shift?->name, 'date' => $day->date->toDateString(), 'reason' => $reason],
            $before, $day->only(['status', 'starts_at', 'ends_at', 'note']));

        $this->tell($day, match ($day->status) {
            ShiftDay::LEAVE => 'سُجّل لك يوم إجازة',
            ShiftDay::CANCELLED => 'أُلغي دوامك',
            default => 'تغيّر وقت دوامك',
        });

        return $day;
    }

    public function remove(ShiftDay $day, ?string $reason, User $by): void
    {
        $this->update($day, ['status' => ShiftDay::CANCELLED], $reason, $by);
    }

    /**
     * Two cells exchange their people in one step: each takes the other's shift and date, with that cell's times; the
     * rows they leave stay, cancelled.
     */
    public function swap(ShiftDay $a, ShiftDay $b, ?string $reason, User $by, string $source = ShiftDay::SWAP): void
    {
        if ($a->employee_id === $b->employee_id) {
            throw ValidationException::withMessages(['b' => 'اختاري خانتين لموظفتين مختلفتين.']);
        }
        if ($a->shift_id === $b->shift_id && $a->date->equalTo($b->date)) {
            throw ValidationException::withMessages(['b' => 'الموظفتان في الخانة نفسها؛ اختاري خانة أخرى للتبديل.']);
        }
        if ($a->status !== ShiftDay::WORK || $b->status !== ShiftDay::WORK) {
            throw ValidationException::withMessages(['b' => 'التبديل بين يومي دوام فقط؛ يوم الإجازة يُغيَّر من خانته.']);
        }
        $this->reasonForPast(min($a->date, $b->date), $reason);

        DB::transaction(function () use ($a, $b, $reason, $by, $source) {
            ShiftDay::whereKey([$a->id, $b->id])->lockForUpdate()->get();
            $this->move($a, $b->employee_id, $reason, $by, $source);
            $this->move($b, $a->employee_id, $reason, $by, $source);
            $this->audit->log('shifts.days_swapped', $a, [
                'a' => ['employee' => $a->employee?->name, 'shift' => $a->shift?->name, 'date' => $a->date->toDateString()],
                'b' => ['employee' => $b->employee?->name, 'shift' => $b->shift?->name, 'date' => $b->date->toDateString()],
                'reason' => $reason,
            ]);
        });

        foreach ([$a, $b] as $row) {
            $this->notifyEmployee($row->employee_id, 'shift-swap:'.$row->id, 'تبديل دوام يوم '.self::dayName($row->date).': '.$row->shift?->name);
        }
    }

    /** A colleague takes her cell: her row stays, cancelled; the colleague's row on that shift and date works. */
    public function cover(ShiftDay $day, int $colleagueId, ?string $reason, User $by, string $source = ShiftDay::SWAP): ShiftDay
    {
        return DB::transaction(function () use ($day, $colleagueId, $reason, $by, $source) {
            ShiftDay::whereKey($day->id)->lockForUpdate()->first();
            $new = $this->move($day, $colleagueId, $reason, $by, $source);
            $this->audit->log('shifts.days_swapped', $day, ['cover' => true, 'from' => $day->employee?->name, 'to' => $new->employee?->name, 'shift' => $day->shift?->name, 'date' => $day->date->toDateString(), 'reason' => $reason]);
            $this->notifyEmployee($day->employee_id, 'shift-cover:'.$day->id, 'زميلتك تغطي دوامك يوم '.self::dayName($day->date).': '.$day->shift?->name);
            $this->notifyEmployee($colleagueId, 'shift-cover:'.$new->id, 'أُضيف لك دوام يوم '.self::dayName($day->date).': '.$day->shift?->name);

            return $new;
        });
    }

    public function close(CarbonImmutable $date, ?Shift $shift, string $reason, User $by): ShiftClosure
    {
        $exists = ShiftClosure::whereDate('date', $date->toDateString())
            ->where(fn ($q) => $q->whereNull('shift_id')->when($shift, fn ($q) => $q->orWhere('shift_id', $shift->id)))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['date' => $shift ? 'هذه الفترة أو النادي مغلق في هذا اليوم أصلًا.' : 'النادي مغلق في هذا اليوم أصلًا.']);
        }

        $closure = ShiftClosure::create(['date' => $date->toDateString(), 'shift_id' => $shift?->id, 'reason' => $reason, 'created_by' => $by->id]);
        $this->audit->log('shifts.closed', $closure, ['date' => $date->toDateString(), 'shift' => $shift?->name ?? 'النادي كله', 'reason' => $reason]);
        $this->tellAllOn($closure, 'أُلغي دوامك');

        return $closure;
    }

    public function reopen(ShiftClosure $closure, User $by): void
    {
        $this->audit->log('shifts.reopened', $closure, ['date' => $closure->date->toDateString(), 'shift' => $closure->shift?->name ?? 'النادي كله', 'reason' => $closure->reason]);
        $this->tellAllOn($closure, 'عاد دوامك كما في الجدول');
        $closure->delete();
    }

    /** Her other working rows that date that overlap this one in time, as warnings for the screen. */
    public function overlaps(ShiftDay $day): array
    {
        return ShiftDay::with('shift:id,name')->where('employee_id', $day->employee_id)->whereKeyNot($day->id)
            ->whereDate('date', $day->date->toDateString())->where('status', ShiftDay::WORK)
            ->where('starts_at', '<', $day->ends_at)->where('ends_at', '>', $day->starts_at)
            ->get()->map(fn (ShiftDay $d) => 'لها فترة أخرى في الوقت نفسه: '.$d->shift?->name)->all();
    }

    /** Puts another employee in this row's cell: this row is cancelled, hers works there with this row's times. */
    private function move(ShiftDay $from, int $employeeId, ?string $reason, User $by, string $source): ShiftDay
    {
        $from->update(['status' => ShiftDay::CANCELLED, 'source' => $source, 'note' => $reason, 'changed_by' => $by->id]);
        $existing = ShiftDay::where('shift_id', $from->shift_id)->where('employee_id', $employeeId)->whereDate('date', $from->date->toDateString())->lockForUpdate()->first();
        $values = ['status' => ShiftDay::WORK, 'source' => $source, 'starts_at' => $from->starts_at, 'ends_at' => $from->ends_at, 'note' => $reason, 'changed_by' => $by->id];
        if ($existing) {
            $existing->update($values);

            return $existing;
        }

        return ShiftDay::create($values + ['date' => $from->date->toDateString(), 'shift_id' => $from->shift_id, 'employee_id' => $employeeId, 'branch_id' => $from->branch_id]);
    }

    private function reasonForPast(CarbonImmutable $date, ?string $reason): void
    {
        if ($date->toDateString() < RosterService::today()->toDateString() && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'اكتبي سبب تغيير يوم مضى.']);
        }
    }

    private function tell(ShiftDay $day, string $what): void
    {
        $day->loadMissing('shift:id,name');
        $this->notifyEmployee($day->employee_id, 'shift-day:'.$day->id.':'.now()->getTimestamp(),
            $what.' يوم '.self::dayName($day->date).': '.$day->shift?->name.' '.Shift::hm($day->starts_at).'–'.Shift::hm($day->ends_at));
    }

    private function tellAllOn(ShiftClosure $closure, string $what): void
    {
        ShiftDay::with('shift:id,name')->whereDate('date', $closure->date->toDateString())->where('status', ShiftDay::WORK)
            ->when($closure->shift_id, fn ($q, $id) => $q->where('shift_id', $id))->get()
            ->each(fn (ShiftDay $d) => $this->notifyEmployee($d->employee_id, 'shift-closure:'.$closure->id.':'.$d->id.':'.now()->getTimestamp(),
                $what.' يوم '.self::dayName($d->date).' ('.$closure->reason.')'));
    }

    private function notifyEmployee(int $employeeId, string $key, string $text): void
    {
        $userId = Employee::whereKey($employeeId)->value('user_id');
        $this->notifier->notifyUser($userId, $key, 'shift', $text, route('club.my-shifts'));
    }

    public static function dayName(CarbonImmutable $date): string
    {
        return $date->locale('ar')->translatedFormat('l j F');
    }
}
