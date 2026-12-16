<?php

namespace Tests\Feature;

use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Website\Content\SiteCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Everyone may buy a nutrition package — «التغذية العامة» for 2 OMR, the price being the club's — with no gym
 * membership (owner's decision, 2026-12-15): the website's sign-up offers the nutrition packages beside the plans, and
 * each nutrition card on the price list leads there. Online, the package is sold on its own invoice and activated only
 * once paid (ActivatePaidItems); paying at the desk sells nothing until the desk sells it. Training packages are still
 * asked about.
 */
class NutritionWithoutMembershipTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function online(Tenant $club): void
    {
        Http::fake(['*/v1/intention/' => Http::response(['client_secret' => 'cs_abc', 'intention_order_id' => 9911], 201), '*' => Http::response([], 200)]);
        $this->asTenant($club, fn () => TenantIntegration::create([
            'provider' => 'paymob', 'is_enabled' => true, 'mode' => 'test',
            'credentials' => ['secret_key' => 'sk_test', 'public_key' => 'pk_test', 'hmac_secret' => 'h', 'integration_ids' => '111'],
        ]));
    }

    /** @return array{0: PtPackage, 1: PtPackage} the general nutrition package and a training one */
    private function packages(Tenant $club): array
    {
        return $this->asTenant($club, fn () => [
            PtPackage::create(['name' => 'التغذية العامة', 'service' => 'nutrition', 'sessions_count' => 0, 'validity_days' => 30, 'price' => '2.000', 'is_active' => true, 'is_public' => true]),
            PtPackage::create(['name' => 'تدريب 8 جلسات', 'service' => 'training', 'sessions_count' => 8, 'price' => '80.000', 'is_active' => true, 'is_public' => true]),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function signUp(Tenant $club, array $overrides = [])
    {
        return $this->post(route('site.join.store', ['club' => $club->slug]), $overrides + [
            'full_name' => 'نورة الكندية', 'phone' => '9123 4567',
            'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', 'accept_terms' => true, 'pay_now' => true,
        ] + $this->healthForm('no', true));
    }

    public function test_the_sign_up_page_offers_the_training_and_nutrition_packages_and_the_price_list_leads_there(): void
    {
        $club = $this->club();
        [$general, $training] = $this->packages($club);

        $this->get(route('site.join', ['club' => $club->slug, 'package' => $general->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Site/Join')->where('selectedPackage', $general->id)
                ->has('packages', 2)->where('packages.0.id', $training->id)->where('packages.1.id', $general->id)->where('packages.1.price', '2.000'));

        $cards = $this->asTenant($club, fn () => collect(app(SiteCatalogue::class)->groups())->flatMap(fn ($g) => $g['items'])->keyBy('name'));
        $this->assertSame(route('site.join', ['club' => $club->slug, 'package' => $general->id]), $cards['التغذية العامة']['join_url']);
        // A training package is subscribed to as well, not asked about (owner's decision, 2026-12-16).
        $this->assertSame(route('site.join', ['club' => $club->slug, 'package' => $training->id]), $cards['تدريب 8 جلسات']['join_url']);

        // Sign-ups closed: no card leads to it.
        $club->forceFill(['settings' => array_merge($club->settings ?? [], ['member_signup_enabled' => false])])->save();
        $this->assertNull($this->asTenant($club, fn () => app(SiteCatalogue::class)->package($general->fresh())['join_url']));
    }

    public function test_bought_online_with_no_membership_the_package_waits_on_its_own_invoice_for_the_payment(): void
    {
        $club = $this->club();
        $this->online($club);
        [$general] = $this->packages($club);
        $marwa = $this->asTenant($club, fn () => Trainer::create(['name' => 'مروة', 'role' => 'nutritionist']));

        $response = $this->signUp($club, ['pt_package_id' => $general->id]);
        $response->assertRedirect();
        $this->assertStringNotContainsString('/portal', (string) $response->headers->get('Location'), 'straight to the payment page');

        $this->asTenant($club, function () use ($general, $marwa) {
            $member = Member::where('phone', '96891234567')->sole();
            $this->assertSame(0, Membership::where('member_id', $member->id)->count(), 'no gym membership');
            $sub = PtSubscription::where('member_id', $member->id)->sole();
            $this->assertSame([$general->id, PtSubscription::PENDING, $marwa->id], [$sub->pt_package_id, $sub->status, $sub->trainer_id]);
            $invoice = Invoice::findOrFail($sub->invoice_id);
            $this->assertSame('2.000', (string) $invoice->total);
            $this->assertTrue($invoice->isOpen());
        });
    }

    public function test_paying_at_the_desk_sells_nothing_until_the_desk_sells_the_package(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        [$general] = $this->packages($club);
        $reception = $this->staff($club, 'reception');

        $this->signUp($club, ['pt_package_id' => $general->id, 'pay_now' => false])->assertRedirect(route('portal.dashboard', ['club' => $club->slug]));
        $member = $this->asTenant($club, fn () => Member::where('phone', '96891234567')->sole());
        $this->assertSame(0, $this->asTenant($club, fn () => PtSubscription::count() + Membership::count()));
        $alert = StaffNotification::withoutGlobalScopes()->where('user_id', $reception->id)->where('key', 'website-signup:'.$member->id)->sole();
        $this->assertStringContainsString('التغذية العامة', $alert->text);

        $this->post(route('portal.logout', ['club' => $club->slug]));
        $this->actingAs($reception)->get(route('club.reception'))->assertInertia(fn (AssertableInertia $p) => $p->has('websiteSignups', 1));
        $this->actingAs($reception)->post(route('club.pt.store', $member), ['pt_package_id' => $general->id, 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->actingAs($reception)->get(route('club.reception'))->assertInertia(fn (AssertableInertia $p) => $p->has('websiteSignups', 0));
        $this->assertNotNull($alert->fresh()->read_at);
        $this->assertSame(PtSubscription::ACTIVE, $this->asTenant($club, fn () => PtSubscription::sole()->status));
    }

    public function test_a_training_package_is_bought_online_with_her_goal_and_health_answers_and_given_to_a_trainer(): void
    {
        $club = $this->club();
        $this->online($club);
        [, $training] = $this->packages($club);
        $hanin = $this->asTenant($club, fn () => Trainer::create(['name' => 'حنين', 'role' => 'trainer']));

        // Her goal is asked of a training package.
        $this->signUp($club, ['pt_package_id' => $training->id])->assertSessionHasErrors('goals');
        $this->assertSame(0, $this->asTenant($club, fn () => Member::count()));

        $this->signUp($club, ['pt_package_id' => $training->id, 'goals' => 'إنقاص الوزن وتقوية الظهر', 'email' => 'noura@example.com', 'date_of_birth' => '1995-04-02'])->assertRedirect();
        $this->asTenant($club, function () use ($training, $hanin) {
            $member = Member::where('phone', '96891234567')->sole();
            $this->assertSame(['إنقاص الوزن وتقوية الظهر', 'noura@example.com', '1995-04-02'], [$member->goals, $member->email, $member->date_of_birth?->toDateString()]);
            $this->assertSame('website', $member->health_source, 'her health answers recorded');
            $this->assertNotEmpty($member->health_answers);
            $this->assertSame(0, Membership::where('member_id', $member->id)->count(), 'no gym membership');
            $sub = PtSubscription::where('member_id', $member->id)->sole();
            $this->assertSame([$training->id, PtSubscription::PENDING, $hanin->id], [$sub->pt_package_id, $sub->status, $sub->trainer_id]);
            $this->assertSame('80.000', (string) Invoice::findOrFail($sub->invoice_id)->total);
        });
    }

    public function test_nothing_chosen_is_refused(): void
    {
        $club = $this->club();
        $this->packages($club);

        $this->signUp($club)->assertSessionHasErrors('membership_plan_id');
        $this->assertSame(0, $this->asTenant($club, fn () => Member::count()));
    }
}
