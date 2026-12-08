<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\NutritionProfile;
use App\Modules\Gym\Models\NutritionVisit;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Services\NutritionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsNutrition;
use Tests\TestCase;

/**
 * «تغذيتي» in the member portal (#290): her current plan, her measurements and the next follow-up — never the
 * nutritionist's notes, the assessment or the adherence score; shown only when there is a plan or a measurement.
 */
class NutritionPortalTest extends TestCase
{
    use BuildsClubs, BuildsNutrition, RefreshDatabase;

    public function test_the_member_sees_her_plan_and_progress_only(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $member = $this->member($club, ['password' => 'secret123']);
        $this->activeMembership($club, $member);
        $sub = $this->nutritionSubscription($club, $member, $mine);
        $done = $this->followUp($club, $sub, CarbonImmutable::now()->subDay());
        $next = $this->followUp($club, $sub, CarbonImmutable::now()->addDays(3)->setTime(17, 0));

        $this->actingAs($user);
        $this->asTenant($club, function () use ($member, $done) {
            $service = app(NutritionService::class);
            $service->saveProfile($member, ['goal' => 'medical', 'medications' => 'Metformin', 'height_cm' => 160]);
            $measurement = $service->addMeasurement($member, ['weight_kg' => 70, 'note' => 'سري']);
            $plan = $service->newPlan($member, ['calories' => 1400, 'meals' => [['name' => 'الفطور', 'time' => '08:00', 'options' => ['شوفان']]], 'instructions' => 'اشربي الماء']);
            NutritionVisit::create(['member_id' => $member->id, 'pt_session_id' => $done->id, 'pt_subscription_id' => $done->pt_subscription_id,
                'measurement_id' => $measurement->id, 'plan_id' => $plan->id, 'adherence' => 2, 'notes' => 'ملاحظة الأخصائية']);
            $done->forceFill(['status' => PtSession::COMPLETED])->save();
        });
        auth('web')->logout();

        $this->actingAs($member, 'member');
        $response = $this->get(route('portal.nutrition', ['club' => $club->slug]))->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Portal/Nutrition')
            ->where('plan.version', 1)
            ->where('plan.calories', 1400)
            ->where('plan.meals.0.options.0', 'شوفان')
            ->has('measurements', 1)
            ->where('measurements.0.weight_kg', 70)
            ->where('measurements.0.bmi', 27.3)
            ->missing('measurements.0.note')
            ->missing('profile')
            ->where('next_session.starts_at', $next->starts_at->format('Y-m-d H:i'))
            ->where('member.nutrition', true));
        $content = $response->getContent();
        foreach (['Metformin', 'سري', 'ملاحظة الأخصائية', 'adherence'] as $private) {
            $this->assertStringNotContainsString($private, $content);
        }

        // In Urdu too.
        $this->get('/c/'.$club->slug.'/ur/portal/nutrition')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Portal/Nutrition')->where('locale', 'ur'));

        // A member with nothing in her file: no tab, no page.
        $other = $this->member($club, ['password' => 'secret123']);
        $this->activeMembership($club, $other);
        $this->actingAs($other, 'member');
        $this->get(route('portal.dashboard', ['club' => $club->slug]))->assertInertia(fn (Assert $page) => $page->where('member.nutrition', false));
        $this->get(route('portal.nutrition', ['club' => $club->slug]))->assertNotFound();
        $this->assertSame(1, $this->asTenant($club, fn () => NutritionProfile::count()));
    }
}
