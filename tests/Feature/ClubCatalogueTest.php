<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Access\AccessControlService;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Gym\Services\PtService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The club's catalogue (owner's request, 2026-12-02): plans of N hours and their door window, offers sold between
 * two dates, plans grouped on the website, and training and nutrition packages with an optional validity, months,
 * what they include, the WhatsApp group note and packages without follow-up sessions.
 */
class ClubCatalogueTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const TZ = 'Asia/Muscat';

    private function at(string $muscatTime): void
    {
        $this->travelTo(CarbonImmutable::parse($muscatTime, self::TZ));
    }

    private function hourPass(Tenant $club, int $hours = 1): MembershipPlan
    {
        return $this->plan($club, ['name' => 'ساعة', 'type' => 'gym', 'duration_value' => $hours, 'duration_unit' => 'hour', 'price' => 2, 'freeze_allowed' => false]);
    }

    private function enter(Tenant $club, Member $member): string
    {
        return $this->asTenant($club, fn () => app(AccessControlService::class)->checkIn($member->fresh(), 'manual'))->reason;
    }

    /** @return array<string, mixed> */
    private function visit(Tenant $club, string $route = 'site.home'): array
    {
        auth()->logout();

        return $this->get(route($route, ['club' => $club->slug]))->assertOk()->viewData('page')['props'];
    }

    /** @return list<array<string, mixed>> */
    private function homeGroups(Tenant $club): array
    {
        return collect($this->visit($club)['page']['sections'])->firstWhere('type', 'plans')['feed']['groups'] ?? [];
    }

    private function package(Tenant $club, array $attributes = []): PtPackage
    {
        return $this->asTenant($club, fn () => PtPackage::create($attributes + ['name' => 'باقة', 'sessions_count' => 8, 'price' => 80]));
    }

    private function paidPackage(Tenant $club, PtPackage $package): PtSubscription
    {
        return $this->asTenant($club, function () use ($package, $club) {
            $subscription = app(PtService::class)->sell($this->member($club), $package);
            $invoice = $subscription->invoice()->first();
            app(PaymentService::class)->record($invoice, $invoice->balance(), 'cash');

            return $subscription->fresh();
        });
    }

    public function test_an_hour_plan_is_one_day_and_reads_in_arabic_number_agreement(): void
    {
        $plan = new MembershipPlan(['duration_value' => 1, 'duration_unit' => 'hour']);
        $day = CarbonImmutable::parse('2026-12-02');
        $this->assertSame('2026-12-02', $plan->endDateFrom($day)->toDateString());
        $this->assertSame('ساعة', $plan->durationLabel());
        $this->assertSame('ساعتان', (new MembershipPlan(['duration_value' => 2, 'duration_unit' => 'hour']))->durationLabel());
        $this->assertSame('3 ساعات', (new MembershipPlan(['duration_value' => 3, 'duration_unit' => 'hour']))->durationLabel());
        $this->assertSame('11 ساعة', (new MembershipPlan(['duration_value' => 11, 'duration_unit' => 'hour']))->durationLabel());
        $this->assertContains('hour', MembershipPlan::UNITS);
    }

    public function test_the_door_opens_for_the_hours_of_an_hour_pass_from_the_first_entry(): void
    {
        $club = $this->club();
        $this->at('2026-12-02 09:00:00');
        $member = $this->member($club);
        $membership = $this->activeMembership($club, $member, $this->hourPass($club, 1));
        $this->assertSame('2026-12-02', $membership->starts_on->toDateString());
        $this->assertSame('2026-12-02', $membership->ends_on->toDateString());

        // Bought in the morning, first entry at 16:00: the hour runs from there, not from the sale.
        $this->at('2026-12-02 16:00:00');
        $this->assertSame('ok', $this->enter($club, $member));
        $this->at('2026-12-02 16:45:00');
        $this->assertSame('ok', $this->enter($club, $member), 'back in within the hour');
        $this->at('2026-12-02 17:00:00');
        $this->assertSame('ok', $this->enter($club, $member), 'the hour includes its last minute');
        $this->at('2026-12-02 17:01:00');
        $this->assertSame('hour_pass_over', $this->enter($club, $member));
        $this->at('2026-12-02 22:00:00');
        $this->assertSame('hour_pass_over', $this->enter($club, $member));

        // The next day the pass is over by its date.
        $this->at('2026-12-03 08:00:00');
        $this->assertNotSame('ok', $this->enter($club, $member));
    }

    public function test_a_monthly_member_is_not_held_by_an_hour_window(): void
    {
        $club = $this->club();
        $this->at('2026-12-02 09:00:00');
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->assertSame('ok', $this->enter($club, $member));
        $this->at('2026-12-02 23:00:00');
        $this->assertSame('ok', $this->enter($club, $member));
    }

    public function test_the_plan_form_takes_hours_up_to_a_day_without_freezing(): void
    {
        $club = $this->club();
        $form = ['name' => 'ساعة واحدة', 'allows_gym' => true, 'allows_classes' => false, 'duration_value' => 1, 'duration_unit' => 'hour', 'price' => 2,
            'freeze_allowed' => true, 'max_freeze_days' => 5, 'category' => 'regular'];
        $this->actingAs($this->owner($club))->post(route('club.plans.store'), $form)->assertSessionHasNoErrors();
        $plan = $this->asTenant($club, fn () => MembershipPlan::where('name', 'ساعة واحدة')->firstOrFail());
        $this->assertSame('hour', $plan->duration_unit);
        $this->assertFalse($plan->freeze_allowed);
        $this->assertSame(0, (int) $plan->max_freeze_days);

        $this->actingAs($this->owner($club))->post(route('club.plans.store'), ['duration_value' => 25, 'name' => 'طويلة'] + $form)->assertSessionHasErrors('duration_value');
        $this->actingAs($this->owner($club))->post(route('club.plans.store'), ['category' => 'vip', 'name' => 'أخرى'] + $form)->assertSessionHasErrors('category');
        $this->actingAs($this->owner($club))->post(route('club.plans.store'), ['offer_starts_on' => '2026-12-10', 'offer_ends_on' => '2026-12-01', 'name' => 'عرض'] + $form)
            ->assertSessionHasErrors('offer_ends_on');
    }

    public function test_an_offer_is_shown_and_sold_only_inside_its_window(): void
    {
        $club = $this->club();
        $this->at('2026-12-02 10:00:00');
        $ended = $this->plan($club, ['name' => 'عرض انتهى', 'category' => 'offer', 'offer_ends_on' => '2026-12-01', 'is_public' => true]);
        $future = $this->plan($club, ['name' => 'عرض قادم', 'category' => 'offer', 'offer_starts_on' => '2026-12-05', 'is_public' => true]);
        $live = $this->plan($club, ['name' => 'عرض الافتتاح', 'category' => 'offer', 'offer_starts_on' => '2026-12-01', 'offer_ends_on' => '2026-12-31', 'is_public' => true]);

        $groups = $this->homeGroups($club);
        $this->assertSame(['offer'], array_column($groups, 'key'));
        $this->assertSame(['عرض الافتتاح'], array_column($groups[0]['items'], 'name'));
        $this->assertSame(['2026-12-01', '2026-12-31'], [$groups[0]['items'][0]['offer_starts_on'], $groups[0]['items'][0]['offer_ends_on']]);
        $this->assertSame('العروض', $groups[0]['title']);
        $json = json_encode($this->visit($club, 'site.plans'), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('عرض انتهى', $json);
        $this->assertStringNotContainsString('عرض قادم', $json);
        $this->get(route('site.join', ['club' => $club->slug]))->assertOk()->assertInertia(fn ($p) => $p->where('plans', fn ($plans) => collect($plans)->pluck('name')->all() === ['عرض الافتتاح']));

        // Not sold anywhere outside the window, reception included, with a clear reason; nothing is left behind.
        $member = $this->member($club);
        foreach ([$ended, $future] as $plan) {
            try {
                $this->asTenant($club, fn () => app(MembershipService::class)->sell($member, $plan));
                $this->fail('sold outside its window');
            } catch (BusinessRuleException $e) {
                $this->assertSame('membership.offer_window', $e->rule);
                $this->assertMatchesRegularExpression('/عرض هذه الباقة/u', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->asTenant($club, fn () => Membership::count()));
        // Reception still sees it, so a member asking about it can be told why.
        $this->actingAs($this->owner($club))->get(route('club.reception'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('plans', fn ($plans) => collect($plans)->contains(fn ($p) => $p['name'] === 'عرض انتهى' && $p['on_offer'] === false)));

        $this->assertSame(Membership::PENDING, $this->asTenant($club, fn () => app(MembershipService::class)->sell($member, $live))->status);
    }

    public function test_the_price_list_has_four_groups_and_the_limit_never_hides_one(): void
    {
        $club = $this->club();
        $this->plan($club, ['name' => 'شهري', 'is_public' => true, 'sort' => 1]);
        $this->plan($club, ['name' => 'ربع سنوي', 'is_public' => true, 'sort' => 2]);
        $this->plan($club, ['name' => 'سنوي', 'is_public' => true, 'sort' => 3]);
        $this->plan($club, ['name' => 'سنوي مميز', 'is_public' => true, 'sort' => 4]);
        $this->plan($club, ['name' => 'عرض', 'category' => 'offer', 'is_public' => true]);
        $this->package($club, ['name' => '8 جلسات', 'service' => 'training']);
        $this->package($club, ['name' => 'خاصة', 'service' => 'training', 'is_public' => false]);
        $this->package($club, ['name' => 'متابعة 3 أشهر', 'name_en' => 'Three months', 'service' => 'nutrition', 'sessions_count' => 6, 'validity_days' => null, 'validity_months' => 3,
            'features' => ['خطة غذائية', 'قياسات'], 'features_en' => ['Meal plan', 'Measurements'], 'whatsapp_group' => true, 'price' => 45]);

        $groups = collect($this->homeGroups($club));
        $this->assertSame(['regular', 'offer', 'training', 'nutrition'], $groups->pluck('key')->all());
        $this->assertSame(['اشتراكات اللياقة والأجهزة', 'العروض', 'التدريب الشخصي', 'باقات المتابعة الغذائية'], $groups->pluck('title')->all());
        // The default «أقصى عدد» (3) is per group; the group says how many it sells, so the section links to the rest.
        $this->assertCount(3, $groups[0]['items']);
        $this->assertSame(4, $groups[0]['total']);
        $this->assertSame(1, $groups[1]['total']);
        $this->assertSame(['8 جلسات'], array_column($groups[2]['items'], 'name'));
        $nutrition = $groups[3]['items'][0];
        $this->assertSame(['خطة غذائية', 'قياسات'], $nutrition['features']);
        $this->assertSame('3 أشهر', $nutrition['duration_label']);
        $this->assertSame(6, $nutrition['sessions_count']);
        $this->assertTrue($nutrition['whatsapp_group']);
        $this->assertSame('45.000', $nutrition['price']);
        // A giftable package offers its gift page, as a plan does (package gifts).
        $this->assertStringEndsWith('/gift/package/'.$nutrition['id'], (string) $nutrition['gift_url']);

        // The plans page lists every item of every group.
        $page = collect($this->visit($club, 'site.plans')['groups']);
        $this->assertCount(4, $page->firstWhere('key', 'regular')['items']);

        // English: the groups' headings and the owner's English words.
        auth()->logout();
        $english = $this->get('/c/'.$club->slug.'/en/plans')->assertOk()->viewData('page')['props'];
        $en = collect($english['groups']);
        $this->assertSame('Nutrition follow-up packages', $en->firstWhere('key', 'nutrition')['title']);
        $this->assertSame('Three months', $en->firstWhere('key', 'nutrition')['items'][0]['name']);
        $this->assertSame(['Meal plan', 'Measurements'], $en->firstWhere('key', 'nutrition')['items'][0]['features']);
        $this->assertSame('3 months', $en->firstWhere('key', 'nutrition')['items'][0]['duration_label']);
    }

    public function test_a_combo_monthly_plan_past_the_home_limit_is_still_listed_joinable_and_giftable(): void
    {
        $club = $this->club();
        foreach (['اشتراك الساعة' => 'gym', 'اشتراك اليوم' => 'combo', 'اشتراك الأسبوع' => 'combo'] as $name => $type) {
            $this->plan($club, ['name' => $name, 'type' => $type, 'is_public' => true, 'sort' => 10]);
        }
        $monthly = $this->plan($club, ['name' => 'الاشتراك الشهري الشامل', 'type' => 'combo', 'is_public' => true, 'sort' => 40]);

        // The home section shows three, and counts four: its «عرض كل الباقات» leads to /plans, which lists it.
        $regular = collect($this->homeGroups($club))->firstWhere('key', 'regular');
        $this->assertNotContains('الاشتراك الشهري الشامل', array_column($regular['items'], 'name'));
        $this->assertSame(4, $regular['total']);
        $listed = collect(collect($this->visit($club, 'site.plans')['groups'])->firstWhere('key', 'regular')['items'])->firstWhere('id', $monthly->id);
        $this->assertSame('الاشتراك الشهري الشامل', $listed['name']);
        $this->assertStringEndsWith('/join?plan='.$monthly->id, $listed['join_url']);
        $this->assertStringEndsWith('/gift/plan/'.$monthly->id, (string) $listed['gift_url']);

        // Its sign-up and gift pages open (a plan with classes is sold on the site like any other).
        auth()->logout();
        $this->get(route('site.join', ['club' => $club->slug, 'plan' => $monthly->id]))->assertOk()
            ->assertInertia(fn ($p) => $p->where('selected', $monthly->id)->where('plans', fn ($plans) => collect($plans)->contains('id', $monthly->id)));
        $this->get(route('site.gift.create', ['club' => $club->slug, 'plan' => $monthly->id]))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Site/GiftBuy')->where('plan.id', $monthly->id));
    }

    public function test_a_package_without_validity_does_not_expire_and_months_set_the_end(): void
    {
        $club = $this->club();
        $this->at('2026-12-02 10:00:00');
        $open = $this->paidPackage($club, $this->package($club, ['validity_days' => null]));
        $this->assertSame(PtSubscription::ACTIVE, $open->status);
        $this->assertNull($open->expires_on);

        $months = $this->paidPackage($club, $this->package($club, ['service' => 'nutrition', 'validity_days' => null, 'validity_months' => 2]));
        $this->assertSame('2027-02-01', $months->expires_on->toDateString());

        $days = $this->paidPackage($club, $this->package($club, ['validity_days' => 60]));
        $this->assertSame('2027-01-31', $days->expires_on->toDateString(), 'days keep their old count');

        $this->at('2028-01-01 10:00:00');
        $this->asTenant($club, fn () => app(PtService::class)->expireDue());
        $this->assertSame(PtSubscription::ACTIVE, $open->fresh()->status);
        $this->assertSame(PtSubscription::EXPIRED, $months->fresh()->status);
    }

    public function test_a_package_without_follow_up_sessions_is_never_booked(): void
    {
        $club = $this->club();
        $this->at('2026-12-02 10:00:00');
        $consultation = $this->paidPackage($club, $this->package($club, ['service' => 'nutrition', 'sessions_count' => 0, 'validity_days' => null]));
        $this->assertSame(PtSubscription::COMPLETED, $consultation->status, 'nothing left to give once paid');
        $this->assertSame(0, $consultation->sessions_total);

        $followUp = $this->paidPackage($club, $this->package($club, ['service' => 'nutrition', 'sessions_count' => 0, 'validity_days' => null, 'validity_months' => 1]));
        $this->assertSame(PtSubscription::ACTIVE, $followUp->status, 'active until its end date');
        $trainer = $this->asTenant($club, fn () => Trainer::create(['name' => 'أخصائية', 'is_active' => true]));
        $this->expectException(BusinessRuleException::class);
        $this->asTenant($club, fn () => app(PtService::class)->schedule($followUp, CarbonImmutable::now()->addDay(), $trainer->id));
    }

    public function test_the_packages_form_saves_the_catalogue_fields(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $form = ['name' => 'متابعة شهر', 'service' => 'nutrition', 'sessions_count' => 0, 'session_minutes' => 30, 'price' => 20,
            'validity_days' => null, 'validity_months' => 1, 'features' => ['خطة', ''], 'features_en' => ['Plan'], 'sort' => 2, 'whatsapp_group' => true, 'is_public' => true, 'is_active' => true];
        $this->actingAs($owner)->post(route('club.pt-packages.store'), $form)->assertSessionHasNoErrors();
        $package = $this->asTenant($club, fn () => PtPackage::where('name', 'متابعة شهر')->firstOrFail());
        $this->assertSame(0, $package->sessions_count);
        $this->assertNull($package->validity_days);
        $this->assertSame(1, $package->validity_months);
        $this->assertSame(['خطة'], $package->features);
        $this->assertTrue($package->whatsapp_group);
        $this->assertSame(2, $package->sort);

        // No validity at all: the package does not expire.
        $this->actingAs($owner)->put(route('club.pt-packages.update', $package), ['validity_months' => null] + $form)->assertSessionHasNoErrors();
        $this->assertNull($package->fresh()->validity_months);
        $this->assertNull($package->fresh()->validity_days);
        $this->assertSame('بلا انتهاء', $package->fresh()->validityLabel());
    }
}
