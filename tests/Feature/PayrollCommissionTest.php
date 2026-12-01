<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\PayrollCommission;
use App\Modules\Payroll\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Commissions (owner's decision, 2026-12-01): each employee's rate for training and for nutrition, on the packages
 * sold to her and paid in the month, added to her salary line once — with a bonus the owner adds by hand.
 */
class PayrollCommissionTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** @return array{Trainer, Employee} */
    private function coach(Tenant $club, string $training = '10', string $nutrition = '20'): array
    {
        return $this->asTenant($club, function () use ($training, $nutrition) {
            $trainer = Trainer::create(['name' => 'نورة', 'is_active' => true]);
            $employee = Employee::create(['name' => 'نورة', 'trainer_id' => $trainer->id, 'basic_salary' => '300.000', 'status' => 'active',
                'training_commission' => $training, 'nutrition_commission' => $nutrition]);

            return [$trainer, $employee];
        });
    }

    private function sell(Tenant $club, Trainer $trainer, string $service, string $price): PtSubscription
    {
        $this->actingAs($this->owner($club));

        return $this->asTenant($club, function () use ($trainer, $service, $price, $club) {
            $package = PtPackage::create(['name' => $service === 'nutrition' ? 'برنامج تغذية' : 'تدريب 8 جلسات', 'sessions_count' => 8, 'price' => $price, 'service' => $service]);

            return app(PaidSales::class)->pt($this->member($club), $package, $trainer, ['method' => 'cash']);
        });
    }

    private function openRun(Tenant $club): PayrollRun
    {
        $this->actingAs($this->owner($club))->post(route('club.payroll.store'), ['month' => now()->format('Y-m')])->assertSessionHasNoErrors();

        return $this->asTenant($club, fn () => PayrollRun::firstOrFail());
    }

    public function test_her_rate_of_each_paid_package_is_added_to_her_salary_with_the_details(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        [$trainer] = $this->coach($club);
        $this->sell($club, $trainer, 'training', '100.000');
        $this->sell($club, $trainer, 'nutrition', '50.000');

        $run = $this->openRun($club);
        $item = $this->asTenant($club, fn () => $run->items()->sole());
        $this->assertSame('20.000', $item->commission); // 10% of 100 + 20% of 50
        $this->assertSame('320.000', $item->net);
        $this->asTenant($club, fn () => $this->assertSame(['training', 'nutrition'], PayrollCommission::orderBy('id')->pluck('service')->all()));

        // A bonus by hand, then the line's figures and details on the page.
        $this->actingAs($this->owner($club))->put(route('club.payroll.items.update', $item), ['bonuses' => '15', 'bonus_notes' => 'تميّز'])->assertSessionHasNoErrors();
        $this->assertSame('335.000', $item->fresh()->net);
        $this->actingAs($this->owner($club))->get(route('club.payroll.index'))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('run.items.0.commission', '20.000')->where('run.items.0.bonuses', '15.000')->has('run.items.0.commissions', 2)
            ->where('run.items.0.commissions.0.rate', '10.00'));

        // Approval posts the whole earnings, commission and bonus included.
        $this->actingAs($this->owner($club))->post(route('club.payroll.approve', $run))->assertSessionHasNoErrors();
        $this->assertSame('335.000', $run->fresh()->net);
    }

    public function test_a_package_earns_once_and_a_refresh_picks_up_a_new_sale_and_a_corrected_rate(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        [$trainer, $employee] = $this->coach($club, '10', '0');
        $this->sell($club, $trainer, 'training', '100.000');
        $run = $this->openRun($club);
        $this->assertSame('10.000', $this->asTenant($club, fn () => $run->items()->sole()->commission));

        $this->sell($club, $trainer, 'training', '200.000');
        $this->asTenant($club, fn () => $employee->update(['training_commission' => '15']));
        $this->actingAs($this->owner($club))->post(route('club.payroll.commissions', $run))->assertSessionHasNoErrors();
        $this->assertSame('45.000', $this->asTenant($club, fn () => $run->items()->sole()->commission)); // 15% of 300
        $this->assertSame(2, $this->asTenant($club, fn () => PayrollCommission::count()), 'refreshing twice counts nothing twice');

        // Another trainer's sale and an unpaid nothing: only her own packages.
        $this->asTenant($club, fn () => Trainer::create(['name' => 'أخرى', 'is_active' => true]));
        $this->actingAs($this->owner($club))->post(route('club.payroll.commissions', $run))->assertSessionHasNoErrors();
        $this->assertSame('45.000', $this->asTenant($club, fn () => $run->items()->sole()->commission));
    }

    public function test_rates_are_set_in_her_file_and_the_package_says_its_service(): void
    {
        $club = $this->club();
        [$trainer, $employee] = $this->coach($club, '0', '0');
        $this->actingAs($this->owner($club))->put(route('club.employees.update', $employee), [
            'name' => 'نورة', 'status' => 'active', 'trainer_id' => $trainer->id, 'basic_salary' => '300', 'payment_method' => 'cash',
            'training_commission' => '12.5', 'nutrition_commission' => '7',
        ])->assertSessionHasNoErrors();
        $this->assertSame('12.50', $employee->fresh()->training_commission);
        $this->assertSame('7.00', $employee->fresh()->nutrition_commission);

        $this->actingAs($this->owner($club))->put(route('club.employees.update', $employee), [
            'name' => 'نورة', 'status' => 'active', 'basic_salary' => '300', 'payment_method' => 'cash', 'training_commission' => '101',
        ])->assertSessionHasErrors('training_commission');

        $this->actingAs($this->owner($club))->post(route('club.pt-packages.store'), [
            'name' => 'تغذية شهرية', 'sessions_count' => 4, 'session_minutes' => 30, 'price' => 40, 'validity_days' => 30, 'service' => 'nutrition',
        ])->assertSessionHasNoErrors();
        $this->assertSame('nutrition', $this->asTenant($club, fn () => PtPackage::where('name', 'تغذية شهرية')->sole()->service));
    }
}
