<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Models\TrainerAvailability;
use App\Modules\Gym\Services\PtService;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Services\OrderService;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\TemplateCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The messages that were missing (owner's request, 2026-12-10): a training or nutrition package activated, a session
 * with a coach or a nutritionist booked, reminded and cancelled, and a website order ready for pickup. Each goes through
 * WhatsAppService::queueTemplate (approved template, the member's consent, once per event) and has its switch in
 * «الرسائل التلقائية». The development driver is on: nothing leaves.
 */
class WhatsAppPtAndOrderMessagesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function connect(Tenant $club, bool $approved = true): void
    {
        $this->asTenant($club, function () use ($approved) {
            TemplateCatalog::seedDefaults();
            if ($approved) {
                MessageTemplate::query()->update(['status' => 'approved']);
            }
            TenantIntegration::create(['provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-PT',
                'credentials' => ['phone_number_id' => 'PNID-PT', 'access_token' => 'x'], 'settings' => ['vendor' => 'meta']]);
        });
    }

    private function coach(Tenant $club, string $name, string $role = Trainer::TRAINER): Trainer
    {
        return $this->asTenant($club, function () use ($name, $role) {
            $coach = Trainer::create(['name' => $name, 'role' => $role]);
            foreach (range(0, 6) as $day) {
                TrainerAvailability::create(['trainer_id' => $coach->id, 'weekday' => $day, 'starts_at' => '06:00', 'ends_at' => '23:00']);
            }

            return $coach;
        });
    }

    /** A package sold and paid in cash: activated by the only path there is (InvoicePaid). */
    private function paidPackage(Tenant $club, Member $member, Trainer $coach, array $package = []): PtSubscription
    {
        return $this->asTenant($club, function () use ($member, $coach, $package) {
            $package = PtPackage::create($package + ['name' => 'تدريب 8 جلسات', 'sessions_count' => 8, 'price' => 80, 'validity_days' => 30, 'trainer_id' => $coach->id]);
            $subscription = app(PtService::class)->sell($member, $package, $coach);
            app(PaymentService::class)->record(Invoice::findOrFail($subscription->invoice_id), $subscription->price, 'cash');

            return $subscription->fresh();
        });
    }

    /** @return list<Message> what was queued for this message, skipped ones too */
    private function messages(Tenant $club, string $key): array
    {
        return $this->asTenant($club, fn () => Message::where('template_key', $key)->orderBy('id')->get()->all());
    }

    private function switchOff(Tenant $club, string $event): void
    {
        $this->actingAs($this->owner($club))->put(route('club.automation.update'), ['on' => [$event => false], 'expiry_reminder_days' => [7], 'hour' => 10])
            ->assertSessionHasNoErrors();
    }

    public function test_a_package_activated_is_announced_with_its_sessions_and_validity(): void
    {
        $club = $this->club();
        $this->connect($club);
        $member = $this->member($club, ['full_name' => 'Maryam Al Hinai']);
        $coach = $this->coach($club, 'أمل');

        $subscription = $this->paidPackage($club, $member, $coach);

        [$message] = $this->messages($club, 'pt_package_activated');
        $this->assertSame(Message::SENT, $message->status, 'sent by the worker (sync queue)');
        $this->assertSame('pt_activated:'.$subscription->id, $message->dedupe_key);
        $this->assertSame(['Maryam', 'تدريب 8 جلسات', '8 جلسات', 'حتى '.$subscription->expires_on->format('Y/m/d')], $message->template_params);

        // A nutrition package without sessions or an end date says so, never an empty value (Meta refuses one).
        $nutrition = $this->paidPackage($club, $member, $this->coach($club, 'ريم', Trainer::NUTRITIONIST), ['name' => 'استشارة غذائية', 'service' => 'nutrition', 'sessions_count' => 0, 'validity_days' => null]);
        $params = $this->asTenant($club, fn () => Message::where('dedupe_key', 'pt_activated:'.$nutrition->id)->sole()->template_params);
        $this->assertSame(['Maryam', 'استشارة غذائية', 'دون جلسات متابعة', 'دون تاريخ انتهاء'], $params);
    }

    public function test_a_session_booked_and_cancelled_names_the_coach_or_the_nutritionist(): void
    {
        $club = $this->club();
        $this->connect($club);
        $member = $this->member($club, ['full_name' => 'Huda Salim']);
        $coach = $this->coach($club, 'أمل');
        $subscription = $this->paidPackage($club, $member, $coach);
        $at = CarbonImmutable::now()->addDays(2)->setTime(10, 0);

        $session = $this->asTenant($club, fn () => app(PtService::class)->schedule($subscription, $at));
        [$booked] = $this->messages($club, 'pt_session_booked');
        $this->assertSame('pt_booked:'.$session->id, $booked->dedupe_key);
        $this->assertSame(['Huda', 'جلسة التدريب الشخصي', 'أمل'], array_slice($booked->template_params, 0, 3));
        $this->assertSame('10:00 ص', $booked->template_params[4]);

        $this->asTenant($club, fn () => app(PtService::class)->close($session, PtSession::CANCELLED, 'ظرف طارئ'));
        [$cancelled] = $this->messages($club, 'pt_session_cancelled');
        $this->assertSame('pt_cancelled:'.$session->id, $cancelled->dedupe_key);
        $this->assertSame(['Huda', 'جلسة التدريب الشخصي', 'أمل'], array_slice($cancelled->template_params, 0, 3));
        $this->assertStringNotContainsString('ظرف طارئ', (string) $cancelled->body, 'staff notes stay in the panel');

        // A nutrition follow-up is with a nutritionist.
        $nutritionist = $this->coach($club, 'ريم', Trainer::NUTRITIONIST);
        $followUp = $this->paidPackage($club, $member, $nutritionist, ['name' => 'متابعة شهرية', 'service' => 'nutrition', 'sessions_count' => 4]);
        $this->asTenant($club, fn () => app(PtService::class)->schedule($followUp, $at->addDay()));
        $this->assertSame(['Huda', 'جلسة المتابعة الغذائية', 'ريم'], array_slice($this->messages($club, 'pt_session_booked')[1]->template_params, 0, 3));
    }

    public function test_a_session_is_reminded_once_before_it_with_the_class_reminder_setting(): void
    {
        $club = $this->club();
        $this->connect($club);
        $member = $this->member($club);
        $subscription = $this->paidPackage($club, $member, $this->coach($club, 'أمل'));
        $session = $this->asTenant($club, fn () => app(PtService::class)->schedule($subscription, CarbonImmutable::now()->addDays(2)->setTime(10, 0)));

        Artisan::call('gym:class-reminders');
        $this->assertCount(0, $this->messages($club, 'pt_session_reminder'), 'class reminders are off (0 hours)');

        $club->forceFill(['settings' => array_merge($club->settings ?? [], ['class_reminder_hours' => 24])])->save();
        Artisan::call('gym:class-reminders');
        $this->assertCount(0, $this->messages($club, 'pt_session_reminder'), 'not yet inside the window');

        $this->travelTo($session->starts_at->subHours(20));
        Artisan::call('gym:class-reminders');
        Artisan::call('gym:class-reminders');
        $reminders = $this->messages($club, 'pt_session_reminder');
        $this->assertCount(1, $reminders, 'once however often the job runs');
        $this->assertSame('pt_reminder:'.$session->id, $reminders[0]->dedupe_key);
        $this->assertSame(Message::SENT, $reminders[0]->status);
    }

    public function test_a_switch_off_an_unapproved_template_or_no_consent_sends_nothing(): void
    {
        $club = $this->club();
        $this->connect($club);
        $this->switchOff($club, 'pt_session_booked');
        $club = $club->fresh();
        $member = $this->member($club);
        $subscription = $this->paidPackage($club, $member, $this->coach($club, 'أمل'));
        $this->asTenant($club, fn () => app(PtService::class)->schedule($subscription, CarbonImmutable::now()->addDays(2)->setTime(10, 0)));
        $this->assertCount(0, $this->messages($club, 'pt_session_booked'));
        $this->assertCount(1, $this->messages($club, 'pt_package_activated'), 'the other switches stay on');

        // Not approved by Meta: kept as skipped, with the reason.
        $draft = $this->club('Draft club');
        $this->connect($draft, approved: false);
        $this->paidPackage($draft, $this->member($draft), $this->coach($draft, 'أمل'));
        [$skipped] = $this->messages($draft, 'pt_package_activated');
        $this->assertSame([Message::SKIPPED, 'template_not_approved'], [$skipped->status, $skipped->error_code]);

        // The member did not agree to service messages.
        $other = $this->club('Consent club');
        $this->connect($other);
        $this->paidPackage($other, $this->member($other, ['whatsapp_opt_in' => false]), $this->coach($other, 'أمل'));
        [$refused] = $this->messages($other, 'pt_package_activated');
        $this->assertSame([Message::SKIPPED, 'opted_out'], [$refused->status, $refused->error_code]);
    }

    private function order(Tenant $club, ?Member $member, string $phone): Sale
    {
        return $this->asTenant($club, function () use ($member, $phone) {
            $product = Product::create(['name' => 'Protein bar', 'price' => 1.5, 'show_on_website' => true]);
            app(StockService::class)->move($product, 10, 'adjustment', null, 'opening', 0.8);

            return app(OrderService::class)->place([['product_id' => $product->id, 'quantity' => 1]], ['name' => 'Salma', 'phone' => $phone], 'pickup', $member);
        });
    }

    public function test_an_order_ready_for_pickup_is_announced_once_to_its_member(): void
    {
        $club = $this->club();
        $this->connect($club);
        $club->forceFill(['settings' => array_merge($club->settings ?? [], ['sales' => ['pickup_note' => "من الاستقبال\nبعد الساعة 4 عصرًا"]])])->save();
        $member = $this->member($club, ['full_name' => 'Salma Nasser']);
        $sale = $this->order($club, $member, (string) $member->phone);
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->post(route('club.sales.orders.status', $sale), ['status' => 'preparing'])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->messages($club, 'order_ready'));
        $this->actingAs($reception)->post(route('club.sales.orders.status', $sale), ['status' => 'ready'])->assertSessionHasNoErrors();

        [$message] = $this->messages($club, 'order_ready');
        $this->assertSame([Message::SENT, 'order_ready:'.$sale->id], [$message->status, $message->dedupe_key]);
        $this->assertSame(['Salma', $sale->number, 'من الاستقبال بعد الساعة 4 عصرًا'], $message->template_params, 'one line: WhatsApp refuses line breaks in a value');

        // A guest whose number is one member's is that member; a number of nobody's gets nothing (no consent to hold).
        $guest = $this->order($club, null, (string) $member->phone);
        $stranger = $this->order($club, null, '96899112233');
        foreach ([$guest, $stranger] as $s) {
            $this->actingAs($reception)->post(route('club.sales.orders.status', $s), ['status' => 'ready'])->assertSessionHasNoErrors();
        }
        $this->assertSame(['order_ready:'.$sale->id, 'order_ready:'.$guest->id], array_map(fn ($m) => $m->dedupe_key, $this->messages($club, 'order_ready')));
    }

    public function test_the_automation_page_lists_the_new_switches(): void
    {
        $club = $this->club();
        $this->connect($club);

        $this->actingAs($this->owner($club))->get(route('club.automation.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('events', fn ($events) => collect($events)->pluck('key')
                ->intersect(['pt_package_activated', 'pt_session_booked', 'pt_session_reminder', 'pt_session_cancelled', 'order_ready'])->count() === 5));
    }
}
