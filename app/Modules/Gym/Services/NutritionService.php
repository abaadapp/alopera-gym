<?php

namespace App\Modules\Gym\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Support\BusinessRuleException;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Gym\Models\NutritionProfile;
use App\Modules\Gym\Models\NutritionVisit;
use App\Modules\Gym\Models\PtSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Every write of the nutrition file (#290). The audit log gets the event and the member only — never a health value
 * (the models are not Auditable for that reason).
 */
final class NutritionService
{
    private const PROFILE = ['goal', 'goal_note', 'conditions', 'conditions_other', 'medications', 'supplements', 'allergies', 'avoided_foods',
        'sleep_hours', 'water_liters', 'activity_level', 'work_pattern', 'meals_per_day', 'eating_out', 'sugars', 'notes', 'height_cm'];

    private const PLAN = ['starts_on', 'calories', 'protein_g', 'carbs_g', 'fat_g', 'water_liters', 'instructions'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PtService $pt,
    ) {}

    /** @param array<string, mixed> $data */
    public function saveProfile(Member $member, array $data): NutritionProfile
    {
        $values = Arr::only($data, self::PROFILE);
        $values['conditions'] = array_values($values['conditions'] ?? []) ?: null;
        $profile = NutritionProfile::firstOrNew(['member_id' => $member->id]);
        $profile->fill($values + ['updated_by' => Auth::guard('web')->id()]);
        $profile->created_by ??= Auth::guard('web')->id();
        $profile->save();

        $this->audit->log('nutrition.profile_saved', $member);

        return $profile;
    }

    /** @param array<string, mixed> $data */
    public function addMeasurement(Member $member, array $data): NutritionMeasurement
    {
        if (! $this->hasMeasurementValues($data)) {
            throw new BusinessRuleException('nutrition.empty_measurement', 'اكتبي قياسًا واحدًا على الأقل.', 'weight_kg');
        }

        $measurement = NutritionMeasurement::create(Arr::only($data, NutritionMeasurement::VALUES) + [
            'member_id' => $member->id,
            'measured_on' => $data['measured_on'] ?? CarbonImmutable::today(),
            'note' => $data['note'] ?? null,
            'recorded_by' => Auth::guard('web')->id(),
        ]);
        $this->audit->log('nutrition.measurement_added', $member);

        return $measurement;
    }

    /** Whether a measurement form has at least one measured value (a note alone is not a measurement). @param array<string, mixed> $data */
    public function hasMeasurementValues(array $data): bool
    {
        return collect(NutritionMeasurement::VALUES)->contains(fn (string $key) => isset($data[$key]) && $data[$key] !== '');
    }

    /**
     * A new version of her plan: numbered after the last one under the member's lock (two saves at once never share a
     * number; the unique index backs it). Empty meals and empty option lines are dropped.
     *
     * @param  array<string, mixed>  $data
     */
    public function newPlan(Member $member, array $data): NutritionPlan
    {
        return DB::transaction(function () use ($member, $data) {
            Member::whereKey($member->id)->lockForUpdate()->first();
            $version = (int) NutritionPlan::where('member_id', $member->id)->max('version') + 1;

            $plan = NutritionPlan::create(Arr::only($data, self::PLAN) + [
                'member_id' => $member->id,
                'version' => $version,
                'meals' => self::meals($data['meals'] ?? []),
                'created_by' => Auth::guard('web')->id(),
            ]);
            $this->audit->log('nutrition.plan_saved', $member, ['version' => $version]);

            return $plan;
        });
    }

    /**
     * «حفظ وإنهاء الجلسة»: the day's measurement (when one was written), the new plan version (when the plan was
     * edited), the visit, and the follow-up closed as completed through PtService::close — one transaction, so a
     * refused close (already closed, not started yet) keeps none of it. Her notes go on the visit (encrypted), never on
     * the session. Booking the next appointment is the caller's next, separate step.
     *
     * @param  array{measurement?: array<string, mixed>|null, plan?: array<string, mixed>|null, adherence?: int|null, notes?: string|null, reason?: string|null}  $data
     */
    public function finishVisit(PtSession $session, array $data): NutritionVisit
    {
        return DB::transaction(function () use ($session, $data) {
            if (NutritionVisit::where('pt_session_id', $session->id)->exists()) {
                throw new BusinessRuleException('nutrition.visit_exists', 'سُجّلت زيارة هذه الجلسة من قبل.');
            }
            $member = Member::findOrFail($session->member_id);

            $values = $data['measurement'] ?? [];
            if (! $this->hasMeasurementValues($values) && filled($values['note'] ?? null)) {
                // A note on a measurement with nothing measured would be lost: said, not dropped.
                throw new BusinessRuleException('nutrition.note_without_measurement', 'اكتبي قياسًا مع ملاحظة القياس، أو انقلي الملاحظة إلى ملاحظات الجلسة.', 'measurement.weight_kg');
            }
            // Measured at the session, even when it is written down later.
            $measurement = $this->hasMeasurementValues($values)
                ? $this->addMeasurement($member, ['measured_on' => $session->starts_at->toDateString()] + array_filter($values, fn ($v) => $v !== null && $v !== ''))
                : null;
            $plan = ! empty($data['plan']) ? $this->newPlan($member, $data['plan']) : null;

            $visit = NutritionVisit::create([
                'member_id' => $member->id,
                'pt_session_id' => $session->id,
                'pt_subscription_id' => $session->pt_subscription_id,
                'measurement_id' => $measurement?->id,
                'plan_id' => $plan?->id,
                'adherence' => $data['adherence'] ?? null,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => Auth::guard('web')->id(),
            ]);
            $this->pt->close($session, PtSession::COMPLETED, null, $data['reason'] ?? null);
            $this->audit->log('nutrition.visit_recorded', $member, ['pt_session_id' => $session->id]);

            return $visit;
        });
    }

    /**
     * @param  array<int, mixed>  $meals
     * @return list<array{name: string, time: ?string, options: list<string>}>
     */
    private static function meals(array $meals): array
    {
        return collect($meals)->map(fn ($meal) => [
            'name' => trim((string) ($meal['name'] ?? '')),
            'time' => ($meal['time'] ?? null) ?: null,
            'options' => collect($meal['options'] ?? [])->map(fn ($o) => trim((string) $o))->filter()->values()->all(),
        ])->filter(fn ($meal) => $meal['name'] !== '' || $meal['options'] !== [])->values()->all();
    }
}
