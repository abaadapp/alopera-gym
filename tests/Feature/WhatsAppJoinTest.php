<?php

namespace Tests\Feature;

use App\Core\Support\Phone;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Gym\Models\Coupon;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A new customer's sign-up from the WhatsApp assistant's link (owner's decision, 2026-12-05): the website's sign-up
 * page with the plan chosen and her number taken from the chat, locked; her details and a discount code are hers.
 * Since 2026-12-11 the assistant registers her in the chat (WhatsAppSignupTest); a link sent before still works.
 */
class WhatsAppJoinTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const PHONE = '96891110000';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.app_secret' => 'app-secret']);
        Http::fake([
            '*/v1/intention/' => Http::response(['client_secret' => 'cs_abc', 'intention_order_id' => 9911], 201),
            '*' => Http::response(['messages' => [['id' => 'wamid.OUT']]], 200),
        ]);
    }

    private function assistantClub(): Tenant
    {
        $club = $this->club('Alopera');
        $this->asTenant($club, function () {
            TenantIntegration::create([
                'provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-1',
                'credentials' => ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test'], 'settings' => ['vendor' => 'meta', 'waba_id' => 'WABA-1'],
            ]);
            TenantIntegration::create([
                'provider' => 'paymob', 'is_enabled' => true, 'mode' => 'test',
                'credentials' => ['secret_key' => 'sk', 'public_key' => 'pk', 'hmac_secret' => 'h', 'integration_ids' => '111'],
            ]);
        });
        $club->forceFill(['settings' => array_replace($club->settings ?? [], ['whatsapp_assistant' => ['enabled' => true]])])->save();

        return $club;
    }

    /** @param array<string, mixed> $message */
    private function receive(array $message): TestResponse
    {
        static $n = 0;
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA-1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => 'PNID-1'],
            'contacts' => [['wa_id' => self::PHONE, 'profile' => ['name' => 'Sara']]],
            'messages' => [['from' => self::PHONE, 'id' => 'wamid.JOIN'.(++$n), 'timestamp' => (string) now()->timestamp] + $message],
        ]]]]]];
        $body = json_encode($payload);

        return $this->call('POST', route('webhooks.whatsapp'), [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'), 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
    }

    /**
     * The token of a sign-up link the assistant sent a new customer for this plan before 2026-12-11 (it registers her in
     * the chat since): such a link still works on the website while it lasts.
     */
    private function linkToken(Tenant $club, MembershipPlan $plan): string
    {
        $this->receive(['type' => 'text', 'text' => ['body' => 'مرحبا']]);
        $this->receive(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'a:lang:ar', 'title' => 'عربي']]]);
        $token = Str::random(40);
        $this->asTenant($club, fn () => Conversation::sole()->forceFill(['assistant' => array_merge(Conversation::sole()->assistant ?? [], [
            'join_token' => $token, 'join_until' => now()->addDay()->toIso8601String(),
        ])])->save());

        return $token;
    }

    /** @param array<string, mixed> $overrides */
    private function signUp(Tenant $club, MembershipPlan $plan, array $overrides = []): TestResponse
    {
        return $this->post(route('site.join.store', ['club' => $club->slug]), $overrides + [
            'membership_plan_id' => $plan->id, 'full_name' => 'سارة الهنائية', 'phone' => '9123 4567',
            'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', 'accept_terms' => true, 'pay_now' => true,
        ] + $this->healthForm('no', true));
    }

    public function test_the_link_opens_join_with_the_plan_chosen_and_her_number(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $token = $this->linkToken($club, $plan);

        $this->get(route('site.join', ['club' => $club->slug, 'plan' => $plan->id, 'wa' => $token]))
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Site/Join')
                ->where('selected', $plan->id)->where('whatsappPhone', self::PHONE)->where('wa', $token));
    }

    public function test_signing_up_from_the_link_takes_the_number_from_the_chat_and_applies_the_coupon(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $this->asTenant($club, fn () => Coupon::create(['code' => 'WELCOME10', 'type' => 'percent', 'value' => 10, 'plan_ids' => [$plan->id]]));
        $token = $this->linkToken($club, $plan);

        $this->signUp($club, $plan, ['wa' => $token, 'phone' => '99999999', 'coupon_code' => 'WELCOME10'])->assertSessionHasNoErrors();

        $this->asTenant($club, function () {
            $member = Member::sole();
            $this->assertSame(Phone::normalize(self::PHONE), $member->phone);
            $this->assertSame('whatsapp', $member->source);
            $this->assertTrue((bool) $member->whatsapp_opt_in);
            $chat = Conversation::sole();
            $this->assertSame($member->id, $chat->member_id);
            $this->assertNull($chat->assistant['join_token']);
            $checkout = MembershipCheckout::sole();
            $this->assertSame('WELCOME10', $checkout->coupon_code);
            $this->assertSame('22.500', (string) $checkout->invoice->total);
        });
    }

    public function test_an_expired_or_unknown_token_is_plain_join(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $token = $this->linkToken($club, $plan);
        $this->travel(25)->hours();

        foreach ([$token, str_repeat('a', 40)] as $wa) {
            $this->get(route('site.join', ['club' => $club->slug, 'plan' => $plan->id, 'wa' => $wa]))
                ->assertInertia(fn (AssertableInertia $p) => $p->where('whatsappPhone', null)->where('wa', null));
        }

        $this->signUp($club, $plan, ['wa' => $token])->assertSessionHasNoErrors();
        $this->asTenant($club, function () {
            $member = Member::sole();
            $this->assertSame(Phone::normalize('9123 4567'), $member->phone);
            $this->assertSame('website', $member->source);
        });
    }

    public function test_back_in_the_chat_after_paymob_she_gets_her_open_payment_page(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $this->asTenant($club, fn () => Coupon::create(['code' => 'WELCOME10', 'type' => 'percent', 'value' => 10, 'plan_ids' => [$plan->id]]));
        $token = $this->linkToken($club, $plan);
        // Signed up with a code and sent to Paymob; the card was declined and she is back in the chat.
        $this->signUp($club, $plan, ['wa' => $token, 'coupon_code' => 'WELCOME10'])->assertSessionHasNoErrors();

        $this->receive(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'a:buy:'.$plan->id, 'title' => 'اشتركي الآن']]]);

        $this->asTenant($club, function () {
            $checkout = MembershipCheckout::sole();
            $sent = Message::where('direction', 'outbound')->latest('id')->firstOrFail();
            $this->assertSame('cta_url', $sent->template_params['type']);
            $this->assertStringContainsString('/pay/checkout/'.$checkout->token, $sent->template_params['action']['parameters']['url']);
            $this->assertStringContainsString('22.500', $sent->body);
            $this->assertNull(Conversation::sole()->assistant_paused_until);
        });
    }

    public function test_a_number_registered_meanwhile_is_refused(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $token = $this->linkToken($club, $plan);
        $this->member($club, ['phone' => self::PHONE]);

        $this->signUp($club, $plan, ['wa' => $token])->assertSessionHasErrors('phone');
        $this->asTenant($club, fn () => $this->assertSame(1, Member::count()));
    }
}
