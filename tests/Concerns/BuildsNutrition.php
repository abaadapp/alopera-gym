<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Models\TrainerAvailability;
use App\Modules\Gym\Services\PtService;
use Carbon\CarbonImmutable;

/** The nutritionist, her packages and follow-ups, for the nutrition file's tests (#290). Use with BuildsClubs. */
trait BuildsNutrition
{
    /** @return array{User, Trainer} */
    protected function nutritionist(Tenant $club, string $role = 'nutritionist'): array
    {
        $user = $this->staff($club, $role);

        return [$user, $this->asTenant($club, fn () => Trainer::create(['name' => 'الأخصائية '.$user->id, 'user_id' => $user->id]))];
    }

    /** A paid package (sold and paid as at the counter), active, then set to $status when another is asked for. */
    protected function nutritionSubscription(Tenant $club, Member $member, Trainer $trainer, string $status = PtSubscription::ACTIVE, int $sessions = 4, string $service = 'nutrition'): PtSubscription
    {
        return $this->asTenant($club, function () use ($member, $trainer, $status, $sessions, $service) {
            $package = PtPackage::create(['name' => "{$service} {$sessions}", 'service' => $service, 'sessions_count' => $sessions, 'price' => 40, 'validity_days' => 60]);
            $subscription = app(PtService::class)->sell($member, $package, $trainer);
            app(PaymentService::class)->record($subscription->invoice()->first(), $subscription->price, 'cash');
            $subscription = $subscription->fresh();
            if ($subscription->status !== $status) {
                $subscription->forceFill(['status' => $status])->save();
            }

            return $subscription->fresh();
        });
    }

    protected function followUp(Tenant $club, PtSubscription $subscription, CarbonImmutable $startsAt): PtSession
    {
        return $this->asTenant($club, fn () => PtSession::create([
            'pt_subscription_id' => $subscription->id, 'trainer_id' => $subscription->trainer_id, 'member_id' => $subscription->member_id,
            'starts_at' => $startsAt, 'ends_at' => $startsAt->addHour(), 'status' => PtSession::SCHEDULED,
        ]));
    }

    /** Free every day, all day: the booking rules other than her hours are what the tests are about. */
    protected function alwaysAvailable(Tenant $club, Trainer $trainer): void
    {
        $this->asTenant($club, function () use ($trainer) {
            foreach (range(0, 6) as $day) {
                TrainerAvailability::create(['trainer_id' => $trainer->id, 'weekday' => $day, 'starts_at' => '00:00', 'ends_at' => '23:59']);
            }
        });
    }
}
