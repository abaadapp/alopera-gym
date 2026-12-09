<?php

namespace App\Modules\Gym\Http;

use App\Models\User;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftRequest;
use App\Modules\Gym\Services\Shifts\RosterEditor;
use App\Modules\Gym\Services\Shifts\ShiftRequestService;

/** The staff-shift rows the pages read (2026-12-09). */
final class ShiftPresenter
{
    public static function shift(Shift $shift): array
    {
        return [
            'id' => $shift->id, 'name' => $shift->name, 'kind' => $shift->kind, 'color' => $shift->color,
            'starts_at' => Shift::hm($shift->starts_at), 'ends_at' => Shift::hm($shift->ends_at), 'archived' => $shift->archived_at !== null,
        ];
    }

    /** A person on a day, with how she reads against her punches when a status is given. */
    public static function person(ShiftDay $day, ?array $status = null): array
    {
        return [
            'day_id' => $day->id, 'employee_id' => $day->employee_id, 'employee' => $day->employee?->name,
            'status' => $day->status, 'source' => $day->source, 'note' => $day->note,
            'starts_at' => Shift::hm($day->starts_at), 'ends_at' => Shift::hm($day->ends_at),
            'changed' => $day->source !== ShiftDay::PATTERN,
        ] + ($status ? ['state' => $status['state'], 'late' => $status['late'], 'early' => $status['early'], 'in' => $status['in'], 'out' => $status['out']] : []);
    }

    public static function request(ShiftRequest $r, ?User $viewer = null): array
    {
        return [
            'id' => $r->id, 'type' => $r->type, 'type_label' => ShiftRequest::TYPES[$r->type] ?? $r->type,
            'status' => $r->status, 'status_label' => ShiftRequest::STATUSES[$r->status] ?? $r->status,
            'employee' => $r->employee?->name, 'colleague' => $r->colleague?->name,
            'summary' => self::summary($r), 'reason' => $r->reason,
            'created_at' => $r->created_at?->toIso8601String(), 'decided_at' => $r->decided_at?->toIso8601String(),
            'decided_by' => $r->decider?->staffName(), 'decision_note' => $r->decision_note,
            'can_decide' => $viewer !== null && $r->isOpen() && ShiftRequestService::mayDecide($viewer, $r),
        ];
    }

    /** What the request asks, in a line: «ظهر · الخميس 10 ديسمبر ↔ مسائي · الجمعة 11 ديسمبر». */
    public static function summary(ShiftRequest $r): string
    {
        $cell = fn (?ShiftDay $d) => $d ? $d->shift?->name.' '.Shift::hm($d->starts_at).'–'.Shift::hm($d->ends_at).' · '.RosterEditor::dayName($d->date) : '—';

        return match ($r->type) {
            ShiftRequest::SWAP => $cell($r->day).' ↔ '.$cell($r->colleagueDay),
            ShiftRequest::COVER => $cell($r->day).' ← تغطيها '.$r->colleague?->name,
            ShiftRequest::EMERGENCY => $cell($r->day).' — '.match ($r->change['emergency']['kind'] ?? '') {
                'absent' => 'لن تحضر',
                'leave_at' => 'تخرج الساعة '.$r->change['emergency']['time'],
                'arrive_at' => 'تصل الساعة '.$r->change['emergency']['time'],
                default => '',
            },
            ShiftRequest::CORRECTION => 'بصمة '.$r->change['date'].': '.$r->change['in'].'–'.($r->change['out'] ?? 'بلا انصراف'),
            default => '',
        };
    }
}
