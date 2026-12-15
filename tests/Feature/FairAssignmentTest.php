<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A package sold with no coach chosen goes to the coach of its kind with the fewest packages in hand, so the shares
 * stay even (FairAssignment); a coach staff chose is kept.
 */
class FairAssignmentTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private Tenant $club;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->club();
    }

    private function coach(string $name, string $role = 'trainer', bool $account = true, bool $active = true): Trainer
    {
        return $this->asTenant($this->club, fn () => Trainer::create([
            'name' => $name, 'role' => $role, 'is_active' => $active,
            'user_id' => $account ? $this->staff($this->club, $role === 'nutritionist' ? 'nutritionist' : 'trainer')->id : null,
        ]));
    }

    private function package(string $service = 'training'): PtPackage
    {
        return $this->asTenant($this->club, fn () => PtPackage::create(['name' => 'باقة '.$service.' '.uniqid(), 'service' => $service, 'sessions_count' => 12, 'price' => '100.000', 'is_active' => true]));
    }

    /** @return list<int|null> the coach of each sale, in order */
    private function sell(PtPackage $package, int $times, ?Trainer $chosen = null): array
    {
        return $this->asTenant($this->club, function () use ($package, $times, $chosen) {
            $coaches = [];
            for ($i = 0; $i < $times; $i++) {
                $coaches[] = app(PtService::class)->sell($this->member($this->club), $package, $chosen)->trainer_id;
            }

            return $coaches;
        });
    }

    public function test_packages_with_no_coach_chosen_are_shared_evenly(): void
    {
        $haneen = $this->coach('حنين');
        $ola = $this->coach('علا');

        $given = $this->sell($this->package(), 6);

        $this->assertSame([3, 3], [count(array_keys($given, $haneen->id, true)), count(array_keys($given, $ola->id, true))]);
        // Turn by turn, not three to one then three to the other.
        $this->assertNotSame($given[0], $given[1]);
    }

    public function test_a_coach_with_more_in_hand_waits_until_the_others_catch_up(): void
    {
        $haneen = $this->coach('حنين');
        $package = $this->package();
        $this->sell($package, 2, $haneen); // chosen at the desk: kept
        $ola = $this->coach('علا');

        $this->assertSame([$ola->id, $ola->id], $this->sell($package, 2));
        $this->assertContains($this->sell($package, 1)[0], [$haneen->id, $ola->id]);
    }

    public function test_nutrition_goes_to_nutritionists_and_training_to_trainers(): void
    {
        $trainer = $this->coach('حنين');
        $marwa = $this->coach('مروة', 'nutritionist');
        $duha = $this->coach('ضحى', 'nutritionist');

        $this->assertEqualsCanonicalizing([$marwa->id, $duha->id], $this->sell($this->package('nutrition'), 2));
        $this->assertSame([$trainer->id], $this->sell($this->package(), 1));
    }

    public function test_each_nutrition_package_is_shared_equally_between_the_nutritionists(): void
    {
        $marwa = $this->coach('مروة', 'nutritionist');
        $duha = $this->coach('ضحى', 'nutritionist');
        $general = $this->package('nutrition');
        $monthly = $this->package('nutrition');

        // مروة holds three of the monthly package (chosen at the desk): ضحى's turn would come on every package if
        // nutrition were counted all together. Per package, the general one is still shared one for one.
        $this->sell($monthly, 3, $marwa);
        $given = $this->sell($general, 4);
        $this->assertSame([2, 2], [count(array_keys($given, $marwa->id, true)), count(array_keys($given, $duha->id, true))]);
        $this->assertNotSame($given[0], $given[1]);

        // The monthly package: ضحى until she has as many of it.
        $this->assertSame([$duha->id, $duha->id, $duha->id], $this->sell($monthly, 3));
        $this->assertSame(['monthly' => [3, 3], 'general' => [2, 2]], $this->asTenant($this->club, fn () => [
            'monthly' => [PtSubscription::where('pt_package_id', $monthly->id)->where('trainer_id', $marwa->id)->count(), PtSubscription::where('pt_package_id', $monthly->id)->where('trainer_id', $duha->id)->count()],
            'general' => [PtSubscription::where('pt_package_id', $general->id)->where('trainer_id', $marwa->id)->count(), PtSubscription::where('pt_package_id', $general->id)->where('trainer_id', $duha->id)->count()],
        ]));
    }

    public function test_training_still_counts_every_training_package_together(): void
    {
        $haneen = $this->coach('حنين');
        $ola = $this->coach('علا');
        $this->sell($this->package(), 2, $haneen);

        // Another training package: علا has fewer training packages in hand, so both go to her.
        $this->assertSame([$ola->id, $ola->id], $this->sell($this->package(), 2));
    }

    public function test_an_inactive_coach_or_one_without_an_account_gets_none_while_others_sign_in(): void
    {
        $haneen = $this->coach('حنين');
        $this->coach('علا', active: false);
        $this->coach('بلا حساب', account: false);

        $this->assertSame([$haneen->id, $haneen->id], $this->sell($this->package(), 2));
    }

    public function test_a_finished_package_no_longer_counts_and_a_package_coach_is_kept(): void
    {
        $haneen = $this->coach('حنين');
        $ola = $this->coach('علا');
        $package = $this->package();
        [$first] = $this->sell($package, 1, $haneen);
        $this->asTenant($this->club, fn () => PtSubscription::where('trainer_id', $haneen->id)->update(['status' => PtSubscription::COMPLETED]));

        // Both have none in hand: the tie goes to the one given one least recently (علا, never).
        $this->assertSame([$ola->id], $this->sell($package, 1));

        $own = $this->asTenant($this->club, fn () => PtPackage::create(['name' => 'باقة حنين', 'service' => 'training', 'sessions_count' => 8, 'price' => '80.000', 'is_active' => true, 'trainer_id' => $haneen->id]));
        $this->assertSame([$haneen->id, $haneen->id], $this->sell($own, 2));
        $this->assertSame($haneen->id, $first);
    }
}
