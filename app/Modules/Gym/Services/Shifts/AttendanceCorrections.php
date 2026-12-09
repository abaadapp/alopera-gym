<?php

namespace App\Modules\Gym\Services\Shifts;

use App\Core\Audit\AuditLogger;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * A punch written or corrected by hand, always with a reason (staff_attendance.manage): the manual entry on the employee
 * file, an approved punch-correction request, and (2026-12-09) the edit of a punch already recorded, whose old times
 * stay in the audit trail.
 */
final class AttendanceCorrections
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * A manual entry: a day left open (the checkout never punched) is closed by it rather than refused as overlapping;
     * the punch stays as it was, and the checkout is the one given.
     *
     * @return array{0: StaffAttendance, 1: bool} the row, and whether an open day was closed
     */
    public function record(Employee $employee, CarbonImmutable $in, ?CarbonImmutable $out, string $reason): array
    {
        $this->notFuture($in, $out);

        $open = $out ? StaffAttendance::where('employee_id', $employee->id)->whereNull('clock_out_at')
            ->where('clock_in_at', '>=', $in->startOfDay())->where('clock_in_at', '<', $out)->latest('clock_in_at')->first() : null;
        $overlap = StaffAttendance::where('employee_id', $employee->id)->when($open, fn ($q) => $q->whereKeyNot($open->id))
            ->where('clock_in_at', '<', $out ?? $in->addMinute())
            ->where(fn ($q) => $q->whereNull('clock_out_at')->where('clock_in_at', '>=', $in->startOfDay())->orWhere('clock_out_at', '>', $open ? min($in, $open->clock_in_at) : $in))->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['in' => 'يتداخل مع حضور مسجّل في الوقت نفسه.']);
        }
        if ($open) {
            $open->forceFill(['clock_out_at' => $out, 'notes' => trim(($open->notes ? $open->notes.' — ' : '').$reason)])->save();
            $this->audit->log('staff_attendance.corrected', $open, ['employee' => $employee->name, 'date' => $in->toDateString(), 'closed' => true]);

            return [$open, true];
        }
        $row = StaffAttendance::create([
            'employee_id' => $employee->id, 'user_id' => $employee->user_id, 'branch_id' => $employee->branch_id, 'clock_in_at' => $in, 'clock_out_at' => $out,
            'method' => 'correction', 'notes' => $reason,
        ]);
        $this->audit->log('staff_attendance.corrected', $row, ['employee' => $employee->name, 'date' => $in->toDateString()]);

        return [$row, false];
    }

    /** A recorded punch given other times: never in the future, never overlapping her other punches. */
    public function edit(StaffAttendance $row, CarbonImmutable $in, ?CarbonImmutable $out, string $reason): StaffAttendance
    {
        $this->notFuture($in, $out);
        if ($out && $out->lessThanOrEqualTo($in)) {
            throw ValidationException::withMessages(['out' => 'وقت الانصراف يجب أن يكون بعد وقت الحضور.']);
        }

        $owner = $row->employee_id ? ['employee_id', $row->employee_id] : ['user_id', $row->user_id];
        $overlap = StaffAttendance::where($owner[0], $owner[1])->whereKeyNot($row->id)
            ->where('clock_in_at', '<', $out ?? $in->addMinute())
            ->where(fn ($q) => $q->whereNull('clock_out_at')->where('clock_in_at', '>=', $in->startOfDay())->orWhere('clock_out_at', '>', $in))->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['in' => 'يتداخل مع حضور مسجّل في الوقت نفسه.']);
        }

        $zone = config('app.timezone');
        $old = ['clock_in_at' => $row->clock_in_at->setTimezone($zone)->format('Y-m-d H:i'), 'clock_out_at' => $row->clock_out_at?->setTimezone($zone)->format('Y-m-d H:i')];
        $row->forceFill(['clock_in_at' => $in, 'clock_out_at' => $out, 'notes' => trim(($row->notes ? $row->notes.' — ' : '').$reason)])->save();
        $new = ['clock_in_at' => $in->setTimezone($zone)->format('Y-m-d H:i'), 'clock_out_at' => $out?->setTimezone($zone)->format('Y-m-d H:i')];
        $this->audit->log('staff_attendance.edited', $row, ['employee' => $row->personName(), 'reason' => $reason], $old, $new);

        return $row;
    }

    private function notFuture(CarbonImmutable $in, ?CarbonImmutable $out): void
    {
        if ($in->isFuture()) {
            throw ValidationException::withMessages(['in' => 'وقت الحضور لم يأتِ بعد.']);
        }
        if ($out && $out->isFuture()) {
            throw ValidationException::withMessages(['out' => 'وقت الانصراف لم يأتِ بعد.']);
        }
    }
}
