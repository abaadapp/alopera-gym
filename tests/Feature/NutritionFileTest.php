<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Gym\Models\NutritionProfile;
use App\Modules\Gym\Services\NutritionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The nutrition file (#290): one per member — the first assessment, the measurements across visits, the plan in
 * versions that are never changed, the visits. Health text is encrypted at rest; BMI is worked out, never stored.
 */
class NutritionFileTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_health_text_is_encrypted_at_rest(): void
    {
        $club = $this->club();
        $member = $this->member($club);

        $profile = $this->asTenant($club, fn () => NutritionProfile::create(['member_id' => $member->id, 'goal' => 'lose', 'medications' => 'Metformin']));

        $this->assertNotSame('Metformin', DB::table('gym_nutrition_profiles')->where('id', $profile->id)->value('medications'));
        $this->asTenant($club, fn () => $this->assertSame('Metformin', NutritionProfile::find($profile->id)->medications));
    }

    public function test_bmi_is_computed_not_stored(): void
    {
        $measurement = new NutritionMeasurement(['weight_kg' => 70]);

        $this->assertSame(25.7, $measurement->bmi(165));
        $this->assertNull($measurement->bmi(null));
        $this->assertNull((new NutritionMeasurement(['waist_cm' => 80]))->bmi(165));
    }

    public function test_an_old_plan_version_cannot_be_changed(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $plan = $this->asTenant($club, fn () => NutritionPlan::create(['member_id' => $member->id, 'version' => 1, 'meals' => [['name' => 'الفطور', 'time' => null, 'options' => ['شوفان']]]]));

        $this->expectException(\LogicException::class);
        $this->asTenant($club, fn () => $plan->update(['instructions' => 'changed']));
    }

    public function test_plan_versions_are_numbered_per_member_and_immutable(): void
    {
        $club = $this->club();
        [$a, $b] = [$this->member($club), $this->member($club)];
        $service = app(NutritionService::class);
        $meals = fn (string $option) => ['meals' => [['name' => 'الفطور', 'time' => '07:30', 'options' => [$option, '']], ['name' => '', 'time' => null, 'options' => ['']]]];

        $this->asTenant($club, function () use ($service, $a, $b, $meals) {
            $first = $service->newPlan($a, $meals('شوفان') + ['calories' => 1600]);
            $second = $service->newPlan($a, $meals('بيض'));
            $third = $service->newPlan($a, $meals('خبز أسمر'));
            $other = $service->newPlan($b, $meals('تمر'));

            $this->assertSame([1, 2, 3, 1], [$first->version, $second->version, $third->version, $other->version]);
            // Empty meals and empty option lines are dropped; version 1 is as it was saved.
            $this->assertSame([['name' => 'الفطور', 'time' => '07:30', 'options' => ['شوفان']]], $first->fresh()->meals);
            $this->assertSame(1600, $first->fresh()->calories);
        });
        $this->assertDatabaseHas('audit_logs', ['event' => 'nutrition.plan_saved', 'subject_id' => $a->id]);
    }

    public function test_an_empty_measurement_is_refused(): void
    {
        $club = $this->club();
        $member = $this->member($club);

        $this->asTenant($club, function () use ($member) {
            try {
                app(NutritionService::class)->addMeasurement($member, ['note' => 'x', 'weight_kg' => null]);
                $this->fail('An empty measurement was saved.');
            } catch (BusinessRuleException $e) {
                $this->assertSame('nutrition.empty_measurement', $e->rule);
            }
            $this->assertSame(0, NutritionMeasurement::count());

            $saved = app(NutritionService::class)->addMeasurement($member, ['waist_cm' => 80]);
            $this->assertSame(now()->toDateString(), $saved->measured_on->toDateString());
        });
    }

    public function test_the_audit_log_names_events_not_health_values(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $this->actingAs($this->owner($club));

        $this->asTenant($club, function () use ($member) {
            $service = app(NutritionService::class);
            $service->saveProfile($member, ['goal' => 'medical', 'medications' => 'Metformin', 'conditions' => ['diabetes']]);
            $service->saveProfile($member, ['goal' => 'lose', 'medications' => 'Metformin 500']);
            $service->addMeasurement($member, ['weight_kg' => 81.3, 'note' => 'ضغط مرتفع']);
            $this->assertSame(1, NutritionProfile::count());
            $this->assertSame('lose', NutritionProfile::first()->goal);
        });

        $logs = DB::table('audit_logs')->where('event', 'like', 'nutrition.%')->get();
        $this->assertEqualsCanonicalizing(['nutrition.profile_saved', 'nutrition.profile_saved', 'nutrition.measurement_added'], $logs->pluck('event')->all());
        foreach ($logs as $log) {
            $values = $log->old_values.$log->new_values.$log->properties;
            $this->assertStringNotContainsString('Metformin', $values);
            $this->assertStringNotContainsString('81.3', $values);
            $this->assertStringNotContainsString('diabetes', $values);
        }
        // Not written by the models either (they are not Auditable).
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'like', 'nutrition\\_%')->count());
    }
}
