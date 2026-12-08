<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Gym\Models\NutritionProfile;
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
}
