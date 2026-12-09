<?php

namespace App\Modules\Gym\Services\Shifts;

use App\Core\Audit\AuditLogger;
use App\Core\Notifications\StaffNotifier;
use App\Models\User;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftRequest;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The requests staff send from «دوامي» (2026-12-09). A swap (each takes the other's day) or a cover (a colleague takes
 * hers) waits for the colleague first, then management; an emergency change of a day or a punch correction goes
 * straight to management. A request on a day keeps how that day (and the colleague's) stood when it was sent: approval
 * goes through only if they still stand so and the colleague would not be in two places at once; otherwise it stays
 * pending, to reject or send again. Corrections are decided by staff_attendance.manage, the rest by staff_shifts.manage.
 */
final class ShiftRequestService
{
    public const CORRECTION_DAYS = 30;

    private const STALE = 'تغيّر الجدول بعد إرسال الطلب؛ ارفضيه أو اطلبي إعادة إرساله.';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly StaffNotifier $notifier,
        private readonly RosterEditor $editor,
        private readonly AttendanceCorrections $corrections,
    ) {}

    /** @param  array{type: string, shift_day_id?: ?int, colleague_day_id?: ?int, colleague_id?: ?int, change?: ?array, reason: string}  $data */
    public function create(Employee $me, array $data, User $by): ShiftRequest
    {
        $type = $data['type'];
        $values = ['type' => $type, 'employee_id' => $me->id, 'reason' => $data['reason'], 'created_by' => $by->id];

        if ($type === ShiftRequest::CORRECTION) {
            $values['change'] = $this->correctionChange($me, $data['change'] ?? []);
            $values['status'] = ShiftRequest::PENDING;
        } else {
            $day = $this->ownDay($me, $data['shift_day_id'] ?? null);
            $values['shift_day_id'] = $day->id;
            $snapshot = ['day' => self::snapshot($day)];

            if ($type === ShiftRequest::SWAP) {
                $theirs = ShiftDay::find($data['colleague_day_id'] ?? 0);
                if (! $theirs || $theirs->employee_id === $me->id || $theirs->status !== ShiftDay::WORK || $theirs->date->toDateString() < RosterService::today()->toDateString()
                    || ($theirs->shift_id === $day->shift_id && $theirs->date->equalTo($day->date))) {
                    throw ValidationException::withMessages(['colleague_day_id' => 'اختاري يومًا قادمًا لزميلة.']);
                }
                $this->colleague($me, $theirs->employee_id, 'colleague_day_id');
                $values += ['colleague_day_id' => $theirs->id, 'colleague_id' => $theirs->employee_id];
                $snapshot['colleague_day'] = self::snapshot($theirs);
            } elseif ($type === ShiftRequest::COVER) {
                $values['colleague_id'] = $this->colleague($me, (int) ($data['colleague_id'] ?? 0), 'colleague_id')->id;
            } else {
                $snapshot['emergency'] = $this->emergencyChange($day, $data['change'] ?? []);
            }

            $values['change'] = $snapshot;
            $values['status'] = in_array($type, [ShiftRequest::SWAP, ShiftRequest::COVER], true) ? ShiftRequest::AWAITING_COLLEAGUE : ShiftRequest::PENDING;
        }

        $request = ShiftRequest::create($values);
        $this->audit->log('shifts.request_created', $request, ['type' => $type, 'employee' => $me->name, 'reason' => $request->reason]);
        $request->status === ShiftRequest::AWAITING_COLLEAGUE
            ? $this->toEmployee($request->colleague_id, $request, $me->name.' تطلب منكِ '.($type === ShiftRequest::SWAP ? 'تبديل دوام' : 'تغطية دوامها').$this->dayText($request))
            : $this->toManagement($request, 'طلب '.ShiftRequest::TYPES[$type].' من '.$me->name.$this->dayText($request));

        return $request;
    }

    public function answer(ShiftRequest $request, Employee $colleague, bool $accept): ShiftRequest
    {
        $request = DB::transaction(function () use ($request, $colleague, $accept) {
            $request = ShiftRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== ShiftRequest::AWAITING_COLLEAGUE || $request->colleague_id !== $colleague->id) {
                throw ValidationException::withMessages(['request' => 'هذا الطلب لم يعد بانتظار ردّك.']);
            }
            $request->update(['status' => $accept ? ShiftRequest::PENDING : ShiftRequest::DECLINED, 'colleague_answered_at' => now()]);

            return $request;
        });
        $this->audit->log('shifts.request_answered', $request, ['colleague' => $colleague->name, 'accepted' => $accept]);
        $this->notifier->resolve('shift-request:'.$request->id.':colleague');

        $accept
            ? $this->toManagement($request, 'طلب '.ShiftRequest::TYPES[$request->type].' من '.$request->employee?->name.' وافقت عليه '.$colleague->name.$this->dayText($request))
            : $this->toEmployee($request->employee_id, $request, $colleague->name.' اعتذرت عن طلبك'.$this->dayText($request));

        return $request;
    }

    public function approve(ShiftRequest $request, User $by, ?string $note = null): ShiftRequest
    {
        $this->authorize($request, $by);

        DB::transaction(function () use ($request, $by, $note) {
            $request = ShiftRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== ShiftRequest::PENDING) {
                throw ValidationException::withMessages(['request' => 'هذا الطلب لم يعد بانتظار الاعتماد.']);
            }

            try {
                match ($request->type) {
                    ShiftRequest::SWAP => $this->applySwap($request, $by),
                    ShiftRequest::COVER => $this->applyCover($request, $by),
                    ShiftRequest::EMERGENCY => $this->applyEmergency($request, $by),
                    ShiftRequest::CORRECTION => $this->applyCorrection($request),
                };
            } catch (ValidationException $e) {
                // Whatever refused it (an overlapping punch, a time not yet come…) is said where the list shows it.
                throw ValidationException::withMessages(['request' => collect($e->errors())->flatten()->first()]);
            }

            $request->update(['status' => ShiftRequest::APPROVED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
            $this->audit->log('shifts.request_approved', $request, ['type' => $request->type, 'employee' => $request->employee?->name, 'note' => $note]);
        });

        $request->refresh();
        $this->decided($request, 'اعتُمد');

        return $request;
    }

    public function reject(ShiftRequest $request, User $by, ?string $note = null): ShiftRequest
    {
        $this->authorize($request, $by);
        $request = DB::transaction(function () use ($request, $by, $note) {
            $request = ShiftRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! $request->isOpen()) {
                throw ValidationException::withMessages(['request' => 'هذا الطلب لم يعد مفتوحًا.']);
            }
            $request->update(['status' => ShiftRequest::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);

            return $request;
        });
        $this->audit->log('shifts.request_rejected', $request, ['type' => $request->type, 'employee' => $request->employee?->name, 'note' => $note]);
        $this->decided($request, 'رُفض');

        return $request;
    }

    public function withdraw(ShiftRequest $request, Employee $me): ShiftRequest
    {
        $request = DB::transaction(function () use ($request, $me) {
            $request = ShiftRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->employee_id !== $me->id || ! $request->isOpen()) {
                throw ValidationException::withMessages(['request' => 'لا يمكن سحب هذا الطلب الآن.']);
            }
            $request->update(['status' => ShiftRequest::WITHDRAWN]);

            return $request;
        });
        $this->audit->log('shifts.request_withdrawn', $request, ['type' => $request->type, 'employee' => $me->name]);
        $this->notifier->resolve('shift-request:'.$request->id.':*');

        return $request;
    }

    /** Who decides it: punch corrections staff_attendance.manage, every other request staff_shifts.manage. */
    public static function mayDecide(User $user, ShiftRequest $request): bool
    {
        return $user->can($request->type === ShiftRequest::CORRECTION ? 'staff_attendance.manage' : 'staff_shifts.manage');
    }

    private function authorize(ShiftRequest $request, User $by): void
    {
        abort_unless(self::mayDecide($by, $request), 403);
    }

    private function applySwap(ShiftRequest $request, User $by): void
    {
        [$mine, $theirs] = $this->unchanged($request, ['day' => $request->shift_day_id, 'colleague_day' => $request->colleague_day_id]);
        // Each takes the other's cell: neither may then be in two places at once.
        $this->free($mine->employee_id, $theirs, [$mine->id, $theirs->id]);
        $this->free($theirs->employee_id, $mine, [$mine->id, $theirs->id]);
        $this->editor->swap($mine, $theirs, $request->reason, $by);
    }

    private function applyCover(ShiftRequest $request, User $by): void
    {
        [$mine] = $this->unchanged($request, ['day' => $request->shift_day_id]);
        $this->free($request->colleague_id, $mine, [$mine->id]);
        $this->editor->cover($mine, $request->colleague_id, $request->reason, $by);
    }

    /** Applies to its day even if that day has passed (sent the same day, decided the next). */
    private function applyEmergency(ShiftRequest $request, User $by): void
    {
        [$day] = $this->unchanged($request, ['day' => $request->shift_day_id]);
        $change = $request->change['emergency'];
        $before = $day->only(['status', 'starts_at', 'ends_at']);
        $day->fill(match ($change['kind']) {
            'absent' => ['status' => ShiftDay::LEAVE],
            'leave_at' => ['ends_at' => $change['time']],
            'arrive_at' => ['starts_at' => $change['time']],
        } + ['source' => ShiftDay::REQUEST, 'note' => $request->reason, 'changed_by' => $by->id])->save();
        $this->audit->log('shifts.day_changed', $day, ['change' => 'request', 'request' => $request->id, 'employee' => $day->employee?->name, 'date' => $day->date->toDateString(), 'reason' => $request->reason],
            $before, $day->only(['status', 'starts_at', 'ends_at']));
    }

    private function applyCorrection(ShiftRequest $request): void
    {
        $change = $request->change;
        $in = CarbonImmutable::parse($change['date'].' '.$change['in']);
        $out = ! empty($change['out']) ? CarbonImmutable::parse($change['date'].' '.$change['out']) : null;
        $reason = 'طلب تصحيح: '.$request->reason;
        $row = ! empty($change['staff_attendance_id']) ? StaffAttendance::where('employee_id', $request->employee_id)->find($change['staff_attendance_id']) : null;

        $row ? $this->corrections->edit($row, $in, $out, $reason) : $this->corrections->record($request->employee, $in, $out, $reason);
    }

    /**
     * The days the request names, locked, as they stood when it was sent; otherwise the request is stale.
     *
     * @param  array<string, ?int>  $ids  snapshot key => day id
     * @return list<ShiftDay>
     */
    private function unchanged(ShiftRequest $request, array $ids): array
    {
        $days = [];
        foreach ($ids as $key => $id) {
            $day = $id ? ShiftDay::whereKey($id)->lockForUpdate()->first() : null;
            if (! $day || self::snapshot($day) !== ($request->change[$key] ?? null)) {
                throw ValidationException::withMessages(['request' => self::STALE]);
            }
            $days[] = $day;
        }

        return $days;
    }

    /** The employee has no other working row that date overlapping this cell (rows being moved excepted). */
    private function free(int $employeeId, ShiftDay $cell, array $except): void
    {
        $busy = ShiftDay::where('employee_id', $employeeId)->whereKeyNot($except)->whereDate('date', $cell->date->toDateString())
            ->where('status', ShiftDay::WORK)->where('starts_at', '<', $cell->ends_at)->where('ends_at', '>', $cell->starts_at)->exists();
        if ($busy) {
            throw ValidationException::withMessages(['request' => 'الزميلة لها دوام آخر في الوقت نفسه الآن؛ ارفضي الطلب أو عدّلي الجدول أولًا.']);
        }
    }

    private function ownDay(Employee $me, ?int $id): ShiftDay
    {
        $day = $id ? ShiftDay::where('employee_id', $me->id)->find($id) : null;
        if (! $day || $day->status !== ShiftDay::WORK || $day->date->toDateString() < RosterService::today()->toDateString()) {
            throw ValidationException::withMessages(['shift_day_id' => 'اختاري يومًا قادمًا من دوامك.']);
        }

        return $day;
    }

    /** A colleague with her own account (she must answer), still in service, not herself. */
    private function colleague(Employee $me, int $id, string $field): Employee
    {
        $colleague = Employee::whereKeyNot($me->id)->whereNotNull('user_id')->where('status', '!=', 'terminated')->find($id);
        if (! $colleague) {
            throw ValidationException::withMessages([$field => 'اختاري زميلة لها حساب في النظام.']);
        }

        return $colleague;
    }

    /** @return array{kind: string, time: ?string} */
    private function emergencyChange(ShiftDay $day, array $change): array
    {
        $kind = $change['kind'] ?? null;
        $time = $change['time'] ?? null;
        if (! in_array($kind, ['absent', 'leave_at', 'arrive_at'], true)) {
            throw ValidationException::withMessages(['change.kind' => 'اختاري نوع التغيير.']);
        }
        if ($kind !== 'absent' && (! $time || ! preg_match('/^\d{2}:\d{2}$/', $time) || $time <= Shift::hm($day->starts_at) || $time >= Shift::hm($day->ends_at))) {
            throw ValidationException::withMessages(['change.time' => 'اختاري وقتًا داخل دوامك ('.Shift::hm($day->starts_at).'–'.Shift::hm($day->ends_at).').']);
        }

        return ['kind' => $kind, 'time' => $kind === 'absent' ? null : $time];
    }

    /** @return array{date: string, in: string, out: ?string, staff_attendance_id: ?int} */
    private function correctionChange(Employee $me, array $change): array
    {
        $today = RosterService::today();
        $date = $change['date'] ?? null;
        if (! $date || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > $today->toDateString() || $date < $today->subDays(self::CORRECTION_DAYS)->toDateString()) {
            throw ValidationException::withMessages(['change.date' => 'تصحيح البصمة لأيام آخر '.self::CORRECTION_DAYS.' يومًا فقط، ولا يكون ليوم قادم.']);
        }
        $in = $change['in'] ?? null;
        $out = $change['out'] ?? null;
        if (! $in || ! preg_match('/^\d{2}:\d{2}$/', $in)) {
            throw ValidationException::withMessages(['change.in' => 'اكتبي وقت الحضور الصحيح.']);
        }
        if ($out && (! preg_match('/^\d{2}:\d{2}$/', $out) || $out <= $in)) {
            throw ValidationException::withMessages(['change.out' => 'وقت الانصراف يجب أن يكون بعد وقت الحضور.']);
        }
        $rowId = isset($change['staff_attendance_id']) ? (int) $change['staff_attendance_id'] : null;
        if ($rowId && ! StaffAttendance::where('employee_id', $me->id)->whereKey($rowId)->exists()) {
            throw ValidationException::withMessages(['change.staff_attendance_id' => 'هذه البصمة ليست لكِ.']);
        }

        return ['date' => $date, 'in' => $in, 'out' => $out ?: null, 'staff_attendance_id' => $rowId];
    }

    /** @return array{id: int, employee_id: int, status: string, starts_at: string, ends_at: string} */
    private static function snapshot(ShiftDay $day): array
    {
        return ['id' => (int) $day->id, 'employee_id' => (int) $day->employee_id, 'status' => $day->status, 'starts_at' => Shift::hm($day->starts_at), 'ends_at' => Shift::hm($day->ends_at)];
    }

    private function dayText(ShiftRequest $request): string
    {
        $day = $request->day;
        if ($day) {
            return ' — '.RosterEditor::dayName($day->date).' ('.$day->shift?->name.')';
        }

        return $request->type === ShiftRequest::CORRECTION ? ' — '.$request->change['date'] : '';
    }

    private function decided(ShiftRequest $request, string $word): void
    {
        $this->notifier->resolve('shift-request:'.$request->id.':*');
        $text = $word.' طلبك ('.ShiftRequest::TYPES[$request->type].')'.$this->dayText($request).($request->decision_note ? ': '.$request->decision_note : '');
        $this->toEmployee($request->employee_id, $request, $text, 'decided');
        if ($request->colleague_id && $request->colleague_answered_at) {
            $this->toEmployee($request->colleague_id, $request, $word.' طلب '.ShiftRequest::TYPES[$request->type].' مع '.$request->employee?->name.$this->dayText($request), 'decided-colleague');
        }
    }

    private function toEmployee(?int $employeeId, ShiftRequest $request, string $text, string $step = 'colleague'): void
    {
        $userId = $employeeId ? Employee::whereKey($employeeId)->value('user_id') : null;
        $this->notifier->notifyUser($userId, 'shift-request:'.$request->id.':'.$step, 'shift', $text, route('club.my-shifts'));
    }

    private function toManagement(ShiftRequest $request, string $text): void
    {
        $permission = $request->type === ShiftRequest::CORRECTION ? 'staff_attendance.manage' : 'staff_shifts.manage';
        $this->notifier->notify($permission, 'shift-request:'.$request->id.':pending', 'shift', $text, route('club.shifts.requests'));
    }
}
