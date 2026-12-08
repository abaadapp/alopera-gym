<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Gym\Models\NutritionVisit;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PtService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsNutrition;
use Tests\TestCase;

/**
 * «ابدئي الجلسة» (#290): the nutritionist records the visit — the day's measurement, adherence, notes, a new plan
 * version — and the follow-up closes in the same step, all or nothing; the next appointment is booked after, and a
 * refused one never loses the visit. She books follow-ups for her own packages only.
 */
class NutritionVisitTest extends TestCase
{
    use BuildsClubs, BuildsNutrition, RefreshDatabase;

    /** @return array<string, mixed> */
    private function visitForm(array $extra = []): array
    {
        return $extra + [
            'measurement' => ['weight_kg' => 79.5, 'waist_cm' => 90],
            'adherence' => 4,
            'notes' => 'التزام جيد',
            'plan' => ['calories' => 1500, 'meals' => [['name' => 'الفطور', 'time' => '07:00', 'options' => ['شوفان']]]],
        ];
    }

    public function test_she_records_a_visit_and_the_session_closes(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $this->alwaysAvailable($club, $mine);
        $member = $this->member($club);
        $sub = $this->nutritionSubscription($club, $member, $mine);
        $session = $this->followUp($club, $sub, CarbonImmutable::now()->addHour());

        $this->travel(70)->minutes();
        $next = CarbonImmutable::now()->addWeek()->setTime(10, 0);
        $this->actingAs($user)->post(route('club.nutrition.visit.store', $session), $this->visitForm(['next_at' => $next->format('Y-m-d H:i')]))
            ->assertRedirect(route('club.nutrition.show', $sub->id))->assertSessionHasNoErrors()->assertSessionMissing('warning');

        $this->asTenant($club, function () use ($session, $sub, $next) {
            $this->assertSame(PtSession::COMPLETED, $session->fresh()->status);
            $this->assertNull($session->fresh()->notes);
            $this->assertSame(1, (int) $sub->fresh()->sessions_used);
            $visit = NutritionVisit::sole();
            $this->assertSame($session->id, $visit->pt_session_id);
            $this->assertSame(4, $visit->adherence);
            $this->assertSame('التزام جيد', $visit->notes);
            $this->assertSame(79.5, $visit->measurement->weight_kg);
            $this->assertSame(1, $visit->plan->version);
            $this->assertTrue(PtSession::where('pt_subscription_id', $sub->id)->where('status', PtSession::SCHEDULED)
                ->where('starts_at', $next)->exists());
        });
        $this->assertDatabaseHas('audit_logs', ['event' => 'nutrition.visit_recorded', 'subject_id' => $member->id]);
        $this->assertStringNotContainsString('التزام جيد', (string) DB::table('gym_nutrition_visits')->value('notes'));
    }

    public function test_a_phone_follow_up_saves_with_no_measurement_and_no_plan(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $sub = $this->nutritionSubscription($club, $this->member($club), $mine);
        $session = $this->followUp($club, $sub, CarbonImmutable::now()->addHour());

        $this->travel(70)->minutes();
        // As the page sends it: every measurement field empty, the plan untouched (null), no next appointment.
        $this->actingAs($user)->post(route('club.nutrition.visit.store', $session), [
            'measurement' => ['weight_kg' => '', 'body_fat_pct' => '', 'note' => ''],
            'adherence' => null, 'notes' => 'متابعة بالهاتف', 'plan' => null, 'next_at' => null, 'reason' => null,
        ])->assertRedirect(route('club.nutrition.show', $sub->id))->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($session) {
            $visit = NutritionVisit::sole();
            $this->assertNull($visit->measurement_id);
            $this->assertNull($visit->plan_id);
            $this->assertSame(PtSession::COMPLETED, $session->fresh()->status);
            $this->assertSame(0, NutritionMeasurement::count());
        });
    }

    public function test_a_visit_is_all_or_nothing(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $member = $this->member($club);
        $sub = $this->nutritionSubscription($club, $member, $mine);
        $closed = $this->followUp($club, $sub, CarbonImmutable::now()->addHour());
        $future = $this->followUp($club, $sub, CarbonImmutable::now()->addDays(3));

        $this->travel(70)->minutes();
        // Reception closed it meanwhile: the visit is refused, nothing of it is kept.
        $this->asTenant($club, fn () => app(PtService::class)->close($closed, PtSession::COMPLETED));
        $this->actingAs($user)->post(route('club.nutrition.visit.store', $closed), $this->visitForm())->assertSessionHasErrors();
        // Not started yet, and she cannot close early.
        $this->actingAs($user)->post(route('club.nutrition.visit.store', $future), $this->visitForm())->assertSessionHasErrors();

        $this->asTenant($club, function () use ($future) {
            $this->assertSame(0, NutritionVisit::count());
            $this->assertSame(0, NutritionMeasurement::count());
            $this->assertSame(0, NutritionPlan::count());
            $this->assertSame(PtSession::SCHEDULED, $future->fresh()->status);
        });
    }

    public function test_a_refused_next_appointment_keeps_the_visit(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $this->alwaysAvailable($club, $mine);
        $sub = $this->nutritionSubscription($club, $this->member($club), $mine, sessions: 1);
        $session = $this->followUp($club, $sub, CarbonImmutable::now()->addHour());

        $this->travel(70)->minutes();
        // Her last session: closing it completes the package, so there is nothing left to book on.
        $this->actingAs($user)->post(route('club.nutrition.visit.store', $session), $this->visitForm(['next_at' => now()->addWeek()->format('Y-m-d H:i')]))
            ->assertRedirect(route('club.nutrition.show', $sub->id))->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn (string $w) => str_contains($w, 'لم يُحجز'));

        $this->asTenant($club, function () use ($sub) {
            $this->assertSame(1, NutritionVisit::count());
            $this->assertSame(PtSubscription::COMPLETED, $sub->fresh()->status);
            $this->assertSame(0, PtSession::where('status', PtSession::SCHEDULED)->count());
        });
    }

    public function test_the_session_page_shows_what_she_needs(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $member = $this->member($club);
        $sub = $this->nutritionSubscription($club, $member, $mine);
        $session = $this->followUp($club, $sub, CarbonImmutable::now()->addHour());
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $member->id), ['weight_kg' => 80]);
        $this->actingAs($user)->post(route('club.nutrition.plans.store', $member->id), $this->visitForm()['plan']);

        $this->travel(70)->minutes();
        $this->actingAs($user)->get(route('club.nutrition.visit.create', $session))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gym/Nutrition/Visit')
            ->where('session.id', $session->id)
            ->where('session.started', true)
            ->where('last_measurement.weight_kg', 80)
            ->where('current_plan.version', 1)
            ->where('remaining', 3)
            ->where('can_close_early', false));

        // A colleague's follow-up is not found; a closed one sends her back.
        $colleague = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));
        $theirs = $this->followUp($club, $this->nutritionSubscription($club, $this->member($club), $colleague), CarbonImmutable::now()->addMinutes(5));
        $this->actingAs($user)->get(route('club.nutrition.visit.create', $theirs))->assertNotFound();
        $this->asTenant($club, fn () => app(PtService::class)->close($session, PtSession::NO_SHOW));
        $this->actingAs($user)->get(route('club.nutrition.visit.create', $session))->assertRedirect();
    }

    public function test_she_books_only_her_own(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $colleague = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));
        $this->alwaysAvailable($club, $mine);
        $this->alwaysAvailable($club, $colleague);
        $own = $this->nutritionSubscription($club, $this->member($club), $mine);
        $finished = $this->nutritionSubscription($club, $this->member($club), $mine, PtSubscription::COMPLETED);
        $theirs = $this->nutritionSubscription($club, $this->member($club), $colleague);
        $at = now()->addDays(2)->setTime(11, 0)->format('Y-m-d H:i');

        $this->assertFalse($user->can('pt.schedule'));
        $this->actingAs($user)->post(route('club.nutrition.book', $own->id), ['starts_at' => $at])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('club.nutrition.book', $theirs->id), ['starts_at' => $at])->assertNotFound();
        $this->actingAs($user)->post(route('club.nutrition.book', $finished->id), ['starts_at' => $at])->assertForbidden();
        // Still not the general booking.
        $this->actingAs($user)->post(route('club.pt.schedule', $own->id), ['starts_at' => $at])->assertForbidden();

        $this->asTenant($club, function () use ($own, $mine) {
            $booked = PtSession::where('pt_subscription_id', $own->id)->sole();
            $this->assertSame($mine->id, $booked->trainer_id);
            $this->assertSame(1, PtSession::count());
        });
    }

    public function test_a_session_closed_without_a_visit_still_closes(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $session = $this->followUp($club, $this->nutritionSubscription($club, $this->member($club), $mine), CarbonImmutable::now()->addHour());

        $this->travel(70)->minutes();
        $this->actingAs($user)->post(route('club.pt.close', $session), ['status' => 'no_show'])->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame(PtSession::NO_SHOW, $session->fresh()->status));
        $this->asTenant($club, fn () => $this->assertSame(0, NutritionVisit::count()));
    }

    public function test_a_deleted_package_keeps_her_files(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $sub = $this->nutritionSubscription($club, $this->member($club), $mine);
        $session = $this->followUp($club, $sub, CarbonImmutable::now()->addHour());
        // The owner takes the package off sale (soft delete) while she still has subscribers on it.
        $this->asTenant($club, fn () => $sub->package()->first()->delete());

        $this->travel(70)->minutes();
        $this->actingAs($user)->get(route('club.nutrition.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 1)->has('appointments', 1));
        $this->actingAs($user)->get(route('club.nutrition.show', $sub->id))->assertOk();
        $this->actingAs($user)->get(route('club.nutrition.visit.create', $session))->assertOk();
    }

    public function test_the_last_session_still_records_after_the_package_expired_overnight(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $sub = $this->nutritionSubscription($club, $this->member($club), $mine);
        $session = $this->followUp($club, $sub, CarbonImmutable::now()->addHour());

        // Her session on the last day; the nightly run expires the package before she records it the next morning.
        $this->travel(1)->day();
        $this->asTenant($club, fn () => $sub->forceFill(['status' => PtSubscription::EXPIRED])->save());

        $this->actingAs($user)->get(route('club.nutrition.visit.create', $session))->assertOk();
        $this->actingAs($user)->post(route('club.nutrition.visit.store', $session), $this->visitForm(['plan' => null]))->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($session) {
            $this->assertSame(PtSession::COMPLETED, $session->fresh()->status);
            // Measured at the session, not on the morning it was written down.
            $this->assertSame($session->starts_at->toDateString(), NutritionVisit::sole()->measurement->measured_on->toDateString());
        });
        // The file itself is hers to read only now.
        $this->actingAs($user)->post(route('club.nutrition.measurements.store', $sub->member_id), ['weight_kg' => 70])->assertForbidden();
    }

    public function test_a_measurement_note_alone_is_not_dropped_silently(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $session = $this->followUp($club, $this->nutritionSubscription($club, $this->member($club), $mine), CarbonImmutable::now()->addHour());

        $this->travel(70)->minutes();
        $this->actingAs($user)->post(route('club.nutrition.visit.store', $session), $this->visitForm(['measurement' => ['weight_kg' => '', 'note' => 'انتفاخ بعد الأكل'], 'plan' => null]))
            ->assertSessionHasErrors('measurement.weight_kg');

        $this->asTenant($club, function () use ($session) {
            $this->assertSame(0, NutritionVisit::count());
            $this->assertSame(PtSession::SCHEDULED, $session->fresh()->status);
        });
    }
}
