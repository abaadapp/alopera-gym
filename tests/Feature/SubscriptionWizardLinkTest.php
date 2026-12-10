<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\TemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «اشتراك جديد» without cash (owner's decision, 2026-12-10): cash stays at the till, the member's file and the invoices.
 * The screen offers «إرسال رابط الدفع بالواتساب» first while online payment works — the member file's link sale
 * (MembershipCheckouts, channel link) sent by the club's number with the payment_link template — and nothing is sold
 * until Paymob confirms the money. Health answers are asked for a new member there too.
 */
class SubscriptionWizardLinkTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function online(Tenant $club, bool $whatsapp = true): void
    {
        Http::fake([
            '*/v1/intention/' => Http::response(['client_secret' => 'cs_abc', 'intention_order_id' => 9911], 201),
            '*' => Http::response(['messages' => [['id' => 'wamid.OK']]], 200),
        ]);
        $this->asTenant($club, function () use ($whatsapp) {
            TenantIntegration::create([
                'provider' => 'paymob', 'is_enabled' => true, 'mode' => 'test',
                'credentials' => ['secret_key' => 'sk_test', 'public_key' => 'pk_test', 'hmac_secret' => 'hmac', 'integration_ids' => '111'],
            ]);
            if ($whatsapp) {
                TenantIntegration::create([
                    'provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-1',
                    'credentials' => ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test'],
                ]);
                TemplateCatalog::seedDefaults();
                MessageTemplate::query()->update(['status' => 'approved']);
            }
        });
    }

    /** @return array<string, mixed> */
    private function newSubscriber(MembershipPlan $plan, array $overrides = []): array
    {
        return $overrides + [
            'full_name' => 'سارة الهنائية', 'phone' => '9123 4567', 'membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'link',
        ] + $this->healthForm();
    }

    /** @return array{0: int, 1: int, 2: int, 3: int, 4: int} members, checkouts, memberships, invoices, payments */
    private function counts(Tenant $club): array
    {
        return $this->asTenant($club, fn () => [Member::count(), MembershipCheckout::count(), Membership::count(), Invoice::count(), Payment::count()]);
    }

    public function test_the_page_says_whether_the_link_can_be_offered(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->get(route('club.subscriptions.create'))->assertInertia(fn (AssertableInertia $p) => $p->where('onlinePayments', false)->has('healthQuestions', 5));
        $this->online($club);
        $this->actingAs($reception)->get(route('club.subscriptions.create'))->assertInertia(fn (AssertableInertia $p) => $p->where('onlinePayments', true));
    }

    public function test_cash_is_refused_on_this_screen(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        $plan = $this->plan($club);

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['payment_method' => 'cash']))
            ->assertSessionHasErrors('payment_method');
        $this->assertSame([0, 0, 0, 0, 0], $this->counts($club));
    }

    public function test_the_link_is_refused_while_online_payment_is_off(): void
    {
        $club = $this->club();
        $plan = $this->plan($club);

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.subscriptions.store'), $this->newSubscriber($plan))
            ->assertSessionHasErrors('payment_method');
        $this->assertSame([0, 0, 0, 0, 0], $this->counts($club));
    }

    public function test_a_new_subscriber_gets_the_link_on_whatsapp_and_nothing_is_sold_until_she_pays(): void
    {
        $club = $this->club();
        $this->online($club);
        $plan = $this->plan($club, ['name' => 'شهري', 'price' => 25, 'signup_fee' => 5]);
        $reception = $this->staff($club, 'reception');

        $response = $this->actingAs($reception)->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['client_key' => 'wiz-link-1']))->assertSessionHasNoErrors();

        [$member, $checkout] = $this->asTenant($club, fn () => [Member::sole(), MembershipCheckout::sole()]);
        $response->assertRedirect(route('club.subscriptions.create', ['link' => $checkout->id]));
        $this->assertSame([1, 1, 0, 0, 0], $this->counts($club));
        $this->asTenant($club, function () use ($member, $checkout) {
            $this->assertSame('link', $checkout->channel);
            $this->assertSame(MembershipCheckout::OPEN, $checkout->status);
            $this->assertSame($member->id, $checkout->member_id);
            $this->assertSame('reception', $member->health_source);
            // Sent from the club's number with the approved payment_link template, to her, with the page's address.
            $message = Message::where('template_key', 'payment_link')->sole();
            $this->assertSame('96891234567', $message->to_phone);
            $this->assertNotSame(Message::SKIPPED, $message->status);
            $this->assertStringContainsString('/pay/checkout/', (string) $message->template_params[3]);
            $this->assertSame('شهري', $message->template_params[1]);
            $this->assertStringContainsString('30.000', $message->template_params[2]);
        });

        // The page after it: the link, its amount and whether it went out.
        $this->actingAs($reception)->get(route('club.subscriptions.create', ['link' => $checkout->id]))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('linkSent.member.id', $member->id)->where('linkSent.amount', '30.000')->where('linkSent.whatsapp.sent', true)
            ->where('linkSent.url', fn ($url) => str_contains((string) $url, '/pay/checkout/')));

        // Sent twice (a double click): one member, one link, one message.
        $this->actingAs($reception)->post(route('club.subscriptions.store'), $this->newSubscriber($plan, ['client_key' => 'wiz-link-1']))
            ->assertRedirect(route('club.subscriptions.create', ['link' => $checkout->id]));
        $this->assertSame([1, 1, 0, 0, 0], $this->counts($club));
        $this->asTenant($club, fn () => $this->assertSame(1, Message::where('template_key', 'payment_link')->count()));

        // Her page asks for her own health answers before paying, though reception answered for her.
        auth()->logout();
        $this->get(route('site.checkout.show', ['club' => $club->slug, 'token' => $checkout->token]))->assertInertia(fn (AssertableInertia $p) => $p->where('health.needed', true));
    }

    public function test_a_registered_subscriber_gets_the_link_and_her_answers_may_be_updated(): void
    {
        $club = $this->club();
        $this->online($club);
        $plan = $this->plan($club, ['price' => 25]);
        $member = $this->member($club, ['phone' => '96891234567']);
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->post(route('club.subscriptions.store'), ['member_id' => $member->id, 'membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'link'] + $this->healthForm('yes'))
            ->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($member) {
            $this->assertSame('reception', $member->fresh()->health_source);
            $this->assertSame(MembershipCheckout::OPEN, MembershipCheckout::sole()->status);
            $this->assertSame(0, Membership::count());
            $this->assertSame(1, Message::where('template_key', 'payment_link')->count());
        });

        // Her answers, already given, are not asked again on her page.
        $checkout = $this->asTenant($club, fn () => MembershipCheckout::sole());
        auth()->logout();
        $this->get(route('site.checkout.show', ['club' => $club->slug, 'token' => $checkout->token]))->assertInertia(fn (AssertableInertia $p) => $p->where('health.needed', false));
    }

    public function test_who_may_not_edit_members_sells_without_changing_her_answers(): void
    {
        $club = $this->club();
        $this->online($club);
        $plan = $this->plan($club, ['price' => 25]);
        $member = $this->member($club);
        $cashier = $this->staff($club, 'cashier');

        $this->actingAs($cashier)->post(route('club.subscriptions.store'), ['member_id' => $member->id, 'membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'link'] + $this->healthForm('yes'))
            ->assertSessionHasErrors('health');
        $this->assertSame([1, 0, 0, 0, 0], $this->counts($club));

        $this->actingAs($cashier)->post(route('club.subscriptions.store'), ['member_id' => $member->id, 'membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'link'])
            ->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertNull($member->fresh()->health_answers));
    }

    public function test_a_new_subscriber_needs_her_health_answers(): void
    {
        $club = $this->club();
        $this->online($club);
        $plan = $this->plan($club);
        $form = $this->newSubscriber($plan);
        unset($form['health']);

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.subscriptions.store'), $form)->assertSessionHasErrors('health');
        $this->assertSame([0, 0, 0, 0, 0], $this->counts($club));
    }

    public function test_without_whatsapp_the_link_is_made_and_the_page_says_why_it_was_not_sent(): void
    {
        $club = $this->club();
        $this->online($club, whatsapp: false);
        $plan = $this->plan($club, ['price' => 25]);
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->post(route('club.subscriptions.store'), $this->newSubscriber($plan))->assertSessionHasNoErrors();
        $checkout = $this->asTenant($club, fn () => MembershipCheckout::sole());
        $this->actingAs($reception)->get(route('club.subscriptions.create', ['link' => $checkout->id]))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('linkSent.whatsapp.sent', false)->where('linkSent.whatsapp.why', fn ($why) => str_contains((string) $why, 'واتساب')));
    }
}
