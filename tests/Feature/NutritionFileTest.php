<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Gym\Models\NutritionProfile;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\NutritionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsNutrition;
use Tests\TestCase;

/**
 * The nutrition file (#290): one per member — the first assessment, the measurements across visits, the plan in
 * versions that are never changed, the visits. Health text is encrypted at rest; BMI is worked out, never stored.
 */
class NutritionFileTest extends TestCase
{
    use BuildsClubs, BuildsNutrition, RefreshDatabase;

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

    /** @return array<string, mixed> */
    private function planForm(): array
    {
        return ['calories' => 1500, 'protein_g' => 110, 'starts_on' => now()->toDateString(), 'instructions' => 'اشربي الماء',
            'meals' => [['name' => 'الفطور', 'time' => '07:00', 'options' => ['شوفان بالحليب', 'بيضتان وخبز أسمر']], ['name' => 'الغداء', 'time' => null, 'options' => ['دجاج مشوي وسلطة']]]];
    }

    public function test_her_file_is_hers_to_write(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $member = $this->member($club);
        $this->nutritionSubscription($club, $member, $mine);

        $this->actingAs($user)->put(route('club.nutrition.profile', $member->id), ['goal' => 'lose', 'conditions' => ['diabetes'], 'height_cm' => 165, 'allergies' => 'المكسرات'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 80, 'waist_cm' => 92])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('club.nutrition.plans.store', $member->id), $this->planForm())
            ->assertRedirect()->assertSessionHasNoErrors();
        // Out of range, and a measurement with nothing measured, are refused.
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 800])->assertSessionHasErrors('weight_kg');
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $member->id), ['note' => 'بلا قياس'])->assertSessionHasErrors('weight_kg');
        $this->actingAs($user)->put(route('club.nutrition.profile', $member->id), ['goal' => 'fly'])->assertSessionHasErrors('goal');

        $this->asTenant($club, function () use ($member) {
            $this->assertSame(['diabetes'], NutritionProfile::where('member_id', $member->id)->sole()->conditions);
            $this->assertSame('المكسرات', NutritionProfile::first()->allergies);
            $this->assertSame(1, NutritionMeasurement::where('member_id', $member->id)->count());
            $plan = NutritionPlan::where('member_id', $member->id)->sole();
            $this->assertSame(1, $plan->version);
            $this->assertCount(2, $plan->meals);
        });

        $plan = $this->asTenant($club, fn () => NutritionPlan::first());
        $this->actingAs($user)->get(route('club.nutrition.plans.print', $plan->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gym/Nutrition/PlanPrint')
            ->where('plan.version', 1)
            ->where('plan.meals.0.options.1', 'بيضتان وخبز أسمر')
            ->where('member', $member->full_name));
    }

    public function test_a_finished_subscription_leaves_her_the_file_read_only(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $member = $this->member($club);
        $this->nutritionSubscription($club, $member, $mine, PtSubscription::COMPLETED);
        $plan = $this->asTenant($club, fn () => app(NutritionService::class)->newPlan($member, $this->planForm()));

        $this->actingAs($user)->get(route('club.nutrition.plans.print', $plan->id))->assertOk();
        $this->actingAs($user)->put(route('club.nutrition.profile', $member->id), ['goal' => 'lose'])->assertForbidden();
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 80])->assertForbidden();
        $this->actingAs($user)->post(route('club.nutrition.plans.store', $member->id), $this->planForm())->assertForbidden();

        $this->asTenant($club, function () {
            $this->assertSame(0, NutritionProfile::count());
            $this->assertSame(0, NutritionMeasurement::count());
            $this->assertSame(1, NutritionPlan::count());
        });
    }

    public function test_another_nutritionists_member_is_not_found(): void
    {
        $club = $this->club();
        [$user] = $this->nutritionist($club);
        $colleague = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));
        $member = $this->member($club);
        $this->nutritionSubscription($club, $member, $colleague);
        $plan = $this->asTenant($club, fn () => app(NutritionService::class)->newPlan($member, $this->planForm()));

        $this->actingAs($user)->get(route('club.nutrition.plans.print', $plan->id))->assertNotFound();
        $this->actingAs($user)->put(route('club.nutrition.profile', $member->id), ['goal' => 'lose'])->assertNotFound();
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 80])->assertNotFound();
        $this->actingAs($user)->post(route('club.nutrition.plans.store', $member->id), $this->planForm())->assertNotFound();

        // Reception has no nutrition permission at all.
        $reception = $this->staff($club, 'reception');
        $this->actingAs($reception)->get(route('club.nutrition.plans.print', $plan->id))->assertForbidden();
        $this->actingAs($reception)->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 80])->assertForbidden();

        // A member of another club is not found either.
        $other = $this->club('Other');
        $this->actingAs($this->owner($other))->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 80])->assertNotFound();
    }

    public function test_the_file_page_carries_the_file(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $member = $this->member($club);
        $sub = $this->nutritionSubscription($club, $member, $mine);
        $this->actingAs($user)->put(route('club.nutrition.profile', $member->id), ['goal' => 'lose', 'height_cm' => 165]);
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 82, 'measured_on' => now()->subWeek()->toDateString()]);
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 80]);
        $this->actingAs($user)->post(route('club.nutrition.plans.store', $member->id), $this->planForm());
        $this->actingAs($user)->post(route('club.nutrition.plans.store', $member->id), $this->planForm());

        $this->actingAs($user)->get(route('club.nutrition.show', $sub->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gym/Nutrition/Show')
            ->where('access', 'write')
            ->where('profile.goal', 'lose')
            ->where('profile.height_cm', 165)
            ->has('measurements', 2)
            ->where('measurements.0.weight_kg', 82)
            ->where('measurements.1.bmi', 29.4)
            ->where('plan.version', 2)
            ->has('versions', 2)
            ->where('versions.0.version', 2)
            ->where('next_session', null)
            ->where('can_book', true));

        // Her package with this member cancelled only: the file is not hers.
        $gone = $this->member($club);
        $cancelled = $this->nutritionSubscription($club, $gone, $mine, PtSubscription::CANCELLED);
        $this->actingAs($user)->get(route('club.nutrition.show', $cancelled->id))->assertNotFound();
        // Ended: she reads it, with nothing to change.
        $ended = $this->nutritionSubscription($club, $this->member($club), $mine, PtSubscription::EXPIRED);
        $this->actingAs($user)->get(route('club.nutrition.show', $ended->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('access', 'read')->where('can_book', false)->where('profile', null));
    }
}
