<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Models\TrainerAvailability;
use App\Modules\Gym\Services\PtService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A coach's hours restrict nothing (owner's decision, 2027-01-02): a training or nutrition session is booked at any
 * coming time, whether her hours are written or not. Only a real clash with another appointment of hers is refused.
 */
class PtBookingHoursTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** @return array<string, array{0: string, 1: bool}> */
    public static function bookings(): array
    {
        return [
            'training, no hours written' => ['training', false],
            'training, outside her hours' => ['training', true],
            'nutrition, no hours written' => ['nutrition', false],
            'nutrition, outside her hours' => ['nutrition', true],
        ];
    }

    #[DataProvider('bookings')]
    public function test_a_session_is_booked_whatever_her_hours_and_a_clash_is_still_refused(string $service, bool $hours): void
    {
        $club = $this->club();
        $this->asTenant($club, function () use ($club, $service, $hours) {
            $trainer = Trainer::create(['name' => 'حنين']);
            if ($hours) {
                foreach (range(0, 6) as $day) {
                    TrainerAvailability::create(['trainer_id' => $trainer->id, 'weekday' => $day, 'starts_at' => '08:00', 'ends_at' => '12:00']);
                }
            }
            $package = PtPackage::create(['name' => 'باقة', 'service' => $service, 'sessions_count' => 4, 'session_minutes' => 60, 'price' => 40]);
            $pt = app(PtService::class);
            $subscription = $pt->sell($this->member($club), $package, $trainer);
            app(PaymentService::class)->record($subscription->invoice()->first(), $subscription->price, 'cash');
            $at = CarbonImmutable::tomorrow()->setTime(18, 0);

            $this->assertSame(PtSession::SCHEDULED, $pt->schedule($subscription->fresh(), $at)->status);

            try {
                $pt->schedule($subscription->fresh(), $at->addMinutes(30));
                $this->fail('Expected pt.trainer_busy');
            } catch (BusinessRuleException $e) {
                $this->assertSame('pt.trainer_busy', $e->rule);
            }
        });
    }
}
