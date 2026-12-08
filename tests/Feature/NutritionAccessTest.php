<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\NutritionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsNutrition;
use Tests\TestCase;

/**
 * Who reads and who writes a member's nutrition file (#290): the nutritionist writes while her package with the
 * member is current, reads once it has ended, sees nothing when it was only cancelled or is a colleague's.
 */
class NutritionAccessTest extends TestCase
{
    use BuildsClubs, BuildsNutrition, RefreshDatabase;

    public function test_her_access_follows_her_subscription_with_the_member(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club);
        $colleague = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));

        $cases = [
            PtSubscription::ACTIVE => NutritionAccess::WRITE,
            PtSubscription::PENDING => NutritionAccess::WRITE,
            PtSubscription::COMPLETED => NutritionAccess::READ,
            PtSubscription::EXPIRED => NutritionAccess::READ,
            PtSubscription::CANCELLED => null,
        ];
        foreach ($cases as $status => $expected) {
            $member = $this->member($club);
            $this->nutritionSubscription($club, $member, $mine, $status);
            $this->asTenant($club, fn () => $this->assertSame($expected, NutritionAccess::level($user, $member->id), $status));
        }

        // A finished package beside a current one: the current one decides.
        $both = $this->member($club);
        $this->nutritionSubscription($club, $both, $mine, PtSubscription::COMPLETED);
        $this->nutritionSubscription($club, $both, $mine, PtSubscription::ACTIVE);

        $theirs = $this->member($club);
        $this->nutritionSubscription($club, $theirs, $colleague);
        $training = $this->member($club);
        $this->nutritionSubscription($club, $training, $mine, service: 'training');

        $this->asTenant($club, function () use ($user, $both, $theirs, $training, $club) {
            $this->assertSame(NutritionAccess::WRITE, NutritionAccess::level($user, $both->id));
            $this->assertNull(NutritionAccess::level($user, $theirs->id));
            $this->assertNull(NutritionAccess::level($user, $training->id));
            // The owner (and whoever has nutrition.view_all) writes every file with a nutrition package; none without.
            $this->assertSame(NutritionAccess::WRITE, NutritionAccess::level($this->owner($club), $theirs->id));
            $this->assertNull(NutritionAccess::level($this->owner($club), $training->id));
        });

        // An account not linked to a trainer record sees nothing.
        $unlinked = $this->staff($club, 'nutritionist');
        $this->asTenant($club, fn () => $this->assertNull(NutritionAccess::level($unlinked, $both->id)));
    }
}
