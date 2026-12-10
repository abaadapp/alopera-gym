<?php

namespace App\Modules\Gym\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Support\BusinessRuleException;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\TrainingLog;
use App\Modules\Gym\Models\TrainingMeasurement;
use App\Modules\Gym\Models\TrainingProfile;
use App\Modules\Gym\Models\TrainingProgram;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Every write of the training file (2026-12-10), as NutritionService does for the nutrition file. The audit log gets
 * the event and the member only — never a health value (the models are not Auditable for that reason).
 */
final class TrainingService
{
    private const PROFILE = ['goal', 'goal_note', 'fitness_level', 'experience', 'injuries', 'surgeries', 'conditions', 'conditions_other',
        'medications', 'doctor_clearance', 'clearance_note', 'days_per_week', 'preferred_times', 'limitations', 'notes', 'height_cm'];

    private const PROGRAM = ['title', 'goal', 'starts_on', 'ends_on', 'instructions'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PtService $pt,
    ) {}

    /** @param array<string, mixed> $data */
    public function saveProfile(Member $member, array $data): TrainingProfile
    {
        $values = Arr::only($data, self::PROFILE);
        $values['conditions'] = array_values($values['conditions'] ?? []) ?: null;
        $profile = TrainingProfile::firstOrNew(['member_id' => $member->id]);
        $profile->fill($values + ['updated_by' => Auth::guard('web')->id()]);
        $profile->created_by ??= Auth::guard('web')->id();
        $profile->save();

        $this->audit->log('training.profile_saved', $member);

        return $profile;
    }

    /** @param array<string, mixed> $data */
    public function addMeasurement(Member $member, array $data): TrainingMeasurement
    {
        $values = array_filter(Arr::only($data, TrainingMeasurement::VALUES), fn ($v) => $v !== null && $v !== '');
        if ($values === []) {
            throw new BusinessRuleException('training.empty_measurement', 'اكتبي قياسًا أو نتيجة اختبار واحدة على الأقل.', 'weight_kg');
        }

        $measurement = TrainingMeasurement::create($values + [
            'member_id' => $member->id,
            'measured_on' => $data['measured_on'] ?? CarbonImmutable::today(),
            'note' => $data['note'] ?? null,
            'recorded_by' => Auth::guard('web')->id(),
        ]);
        $this->audit->log('training.measurement_added', $member);

        return $measurement;
    }

    /**
     * A new version of her program: numbered after the last one under the member's lock (two saves at once never
     * share a number; the unique index backs it). Exercises without a name, and days with neither a name nor an
     * exercise, are dropped.
     *
     * @param  array<string, mixed>  $data
     */
    public function newProgram(Member $member, array $data): TrainingProgram
    {
        $days = self::days($data['days'] ?? []);
        if ($days === []) {
            throw new BusinessRuleException('training.empty_program', 'أضيفي يومًا فيه تمرين واحد على الأقل.', 'days');
        }

        return DB::transaction(function () use ($member, $data, $days) {
            Member::whereKey($member->id)->lockForUpdate()->first();
            $version = (int) TrainingProgram::where('member_id', $member->id)->max('version') + 1;

            $program = TrainingProgram::create(Arr::only($data, self::PROGRAM) + [
                'member_id' => $member->id,
                'version' => $version,
                'days' => $days,
                'created_by' => Auth::guard('web')->id(),
            ]);
            $this->audit->log('training.program_saved', $member, ['version' => $version]);

            return $program;
        });
    }

    /**
     * «تسجيل الجلسة»: the session's log, and — when it is one of her private sessions still open — the session closed
     * as completed through PtService::close, in one transaction, so a refused close (not started yet without
     * pt.close_early, already closed) keeps no log. A session already marked done is logged without closing it again;
     * a missed or cancelled one is not logged. One log per session (the unique index backs it). Her notes go on the log
     * (encrypted), never on the session. The caller checks she may log it (TrainingAccess::canLogSession).
     *
     * @param  array<string, mixed>  $data
     */
    public function addLog(Member $member, array $data, ?PtSession $session = null): TrainingLog
    {
        return DB::transaction(function () use ($member, $data, $session) {
            if ($session) {
                $session = PtSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                if ((int) $session->member_id !== (int) $member->id) {
                    throw new BusinessRuleException('training.other_member', 'هذه الجلسة لمشتركة أخرى.', 'pt_session_id');
                }
                if (TrainingLog::where('pt_session_id', $session->id)->exists()) {
                    throw new BusinessRuleException('training.log_exists', 'سُجّلت هذه الجلسة من قبل.', 'pt_session_id');
                }
                if (! in_array($session->status, [PtSession::SCHEDULED, PtSession::COMPLETED], true)) {
                    throw new BusinessRuleException('training.session_closed', 'أُغلقت هذه الجلسة غيابًا أو إلغاءً: لا تُسجَّل.', 'pt_session_id');
                }
            }

            $programId = $data['program_id'] ?? null;
            if ($programId && ! TrainingProgram::whereKey($programId)->where('member_id', $member->id)->exists()) {
                throw new BusinessRuleException('training.other_program', 'البرنامج ليس من ملف هذه المشتركة.', 'program_id');
            }

            $log = TrainingLog::create([
                'member_id' => $member->id,
                'pt_session_id' => $session?->id,
                // Done on the session's day, even when it is written down later.
                'logged_on' => $session ? $session->starts_at->toDateString() : ($data['logged_on'] ?? CarbonImmutable::today()),
                'program_id' => $programId,
                'exercises' => self::exercises($data['exercises'] ?? []) ?: null,
                'effort' => $data['effort'] ?? null,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => Auth::guard('web')->id(),
            ]);

            if ($session && $session->status === PtSession::SCHEDULED) {
                $this->pt->close($session, PtSession::COMPLETED, null, $data['reason'] ?? null);
            }
            $this->audit->log('training.log_recorded', $member, $session ? ['pt_session_id' => $session->id] : []);

            return $log;
        });
    }

    /**
     * @param  array<int, mixed>  $days
     * @return list<array{name: string, focus: ?string, exercises: list<array<string, mixed>>}>
     */
    private static function days(array $days): array
    {
        return collect($days)->map(fn ($day) => [
            'name' => trim((string) ($day['name'] ?? '')),
            'focus' => trim((string) ($day['focus'] ?? '')) ?: null,
            'exercises' => self::exercises($day['exercises'] ?? [], withRest: true),
        ])->filter(fn ($day) => $day['name'] !== '' || $day['exercises'] !== [])->values()->all();
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private static function exercises(array $rows, bool $withRest = false): array
    {
        $text = fn ($v) => trim((string) ($v ?? '')) ?: null;

        return collect($rows)->map(fn ($row) => [
            'name' => trim((string) ($row['name'] ?? '')),
            'sets' => isset($row['sets']) && $row['sets'] !== '' ? (int) $row['sets'] : null,
            'reps' => $text($row['reps'] ?? null),
            'weight' => $text($row['weight'] ?? null),
            ...($withRest ? ['rest' => $text($row['rest'] ?? null)] : []),
            'notes' => $text($row['notes'] ?? null),
        ])->filter(fn ($row) => $row['name'] !== '')->values()->all();
    }
}
