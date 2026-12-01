<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\PtPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** Prices and plans changed from the site editor (owner's decision, 2026-12-01): live at once, sold terms kept. */
class SiteQuickPricesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_a_plans_price_and_visibility_and_a_packages_price_are_changed_from_the_site_editor(): void
    {
        $club = $this->club();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $package = $this->asTenant($club, fn () => PtPackage::create(['name' => 'تدريب', 'sessions_count' => 8, 'price' => 80]));
        $member = $this->member($club);
        $sold = $this->activeMembership($club, $member, $plan);
        $owner = $this->owner($club);

        $this->actingAs($owner)->get(route('club.website.edit'))->assertInertia(fn (AssertableInertia $p) => $p->where('prices.plans.0.id', $plan->id)->where('prices.packages.0.id', $package->id));

        $this->put(route('club.website.prices.update'), ['kind' => 'plan', 'id' => $plan->id, 'name' => 'الشهرية', 'price' => '27.5', 'is_public' => false])->assertSessionHasNoErrors();
        $plan->refresh();
        $this->assertSame(['27.500', false], [$plan->price, $plan->is_public]);
        $this->assertSame('25.000', $sold->fresh()->plan_snapshot['price'] ?? $sold->fresh()->price, 'sold terms kept');

        $this->put(route('club.website.prices.update'), ['kind' => 'package', 'id' => $package->id, 'name' => 'تدريب 8 جلسات', 'price' => 90, 'is_public' => true])->assertSessionHasNoErrors();
        $this->assertSame(['تدريب 8 جلسات', '90.000'], [$package->fresh()->name, $package->fresh()->price]);

        $this->put(route('club.website.prices.update'), ['kind' => 'plan', 'id' => $plan->id, 'name' => 'x', 'price' => -1])->assertSessionHasErrors('price');
        $this->actingAs($this->staff($club, 'reception'))->put(route('club.website.prices.update'), ['kind' => 'plan', 'id' => $plan->id, 'name' => 'x', 'price' => 1])->assertForbidden();
    }
}
