<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\PtPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** «الباقات والأسعار» shows every package the club sells (owner, 2026-12-10): the nutrition and training packages too. */
class PlansPagePackagesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_the_plans_page_lists_the_nutrition_and_training_packages(): void
    {
        $club = $this->club();
        $this->plan($club);
        $this->asTenant($club, function () {
            PtPackage::create(['name' => 'البرونزية', 'service' => 'nutrition', 'sessions_count' => 3, 'price' => 10, 'validity_months' => 1, 'is_active' => true]);
            PtPackage::create(['name' => '8 جلسات', 'service' => 'training', 'sessions_count' => 8, 'price' => 60, 'validity_days' => 60, 'is_active' => true]);
        });

        $this->actingAs($this->staff($club, 'reception'))->get(route('club.plans.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('packages', 2)
                ->where('packages', fn ($rows) => collect($rows)->firstWhere('name', 'البرونزية')['service'] === 'nutrition'
                    && collect($rows)->firstWhere('name', 'البرونزية')['price'] === '10.000')
                ->where('can.managePackages', false));
    }
}
