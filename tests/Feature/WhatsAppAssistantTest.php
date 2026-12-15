<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Services\WhatsAppAssistant;
use App\Modules\Messaging\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The WhatsApp assistant (owner's decision, 2026-11-28): her language, a menu of buttons, a plan chosen from the
 * system's plans, and a payment link that sells it once paid — quiet while a person answers the chat.
 */
class WhatsAppAssistantTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const PHONE = '96891110000';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.app_secret' => 'app-secret']);
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.OUT']]], 200)]);
    }

    private function assistantClub(bool $on = true): Tenant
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
        $club->forceFill(['settings' => array_replace($club->settings ?? [], ['whatsapp_assistant' => ['enabled' => $on]])])->save();

        return $club;
    }

    /** @param array<string, mixed> $message */
    private function receive(array $message, string $from = self::PHONE): TestResponse
    {
        static $n = 0;
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA-1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => 'PNID-1'],
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Sara']]],
            'messages' => [['from' => $from, 'id' => 'wamid.IN'.(++$n), 'timestamp' => (string) now()->timestamp] + $message],
        ]]]]]];
        $body = json_encode($payload);

        return $this->call('POST', route('webhooks.whatsapp'), [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'), 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
    }

    private function say(string $text): TestResponse
    {
        return $this->receive(['type' => 'text', 'text' => ['body' => $text]]);
    }

    private function tap(string $id, string $title = 'x', string $kind = 'button_reply'): TestResponse
    {
        return $this->receive(['type' => 'interactive', 'interactive' => ['type' => $kind, $kind => ['id' => $id, 'title' => $title]]]);
    }

    /** @return array<string, mixed> the last interactive object the assistant sent */
    private function lastSent(Tenant $club): array
    {
        $message = $this->asTenant($club, fn () => Message::where('direction', 'outbound')->latest('id')->firstOrFail());

        return ['type' => $message->type, 'body' => $message->body, 'interactive' => $message->template_params];
    }

    public function test_a_new_customer_chooses_her_language_a_plan_and_is_asked_her_name(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);

        $this->say('السلام عليكم');
        $sent = $this->lastSent($club);
        $this->assertSame('button', $sent['interactive']['type']);
        $this->assertSame(['a:lang:ar', 'a:lang:en', 'a:lang:ur'], array_column(array_column($sent['interactive']['action']['buttons'], 'reply'), 'id'));

        $this->tap('a:lang:ar', 'عربي');
        $menu = $this->lastSent($club)['interactive'];
        $this->assertSame('button', $menu['type']);
        $this->assertSame(['a:subscribe', 'a:info', 'a:human'], array_column(array_column($menu['action']['buttons'], 'reply'), 'id'));

        // The club's details: three more buttons.
        $this->tap('a:info', 'معلومات النادي');
        $this->assertSame(['a:schedule', 'a:contact', 'a:menu'], array_column(array_column($this->lastSent($club)['interactive']['action']['buttons'], 'reply'), 'id'));

        // The sections, and gifting under them (2026-12-15); up to three plans: buttons, each one's price in the message.
        $this->tap('a:subscribe', 'الباقات والإهداء');
        $this->assertSame(['a:cat:regular', 'a:gifts'], array_column($this->lastSent($club)['interactive']['action']['sections'][0]['rows'], 'id'));
        $this->tap('a:cat:regular', 'اشتراكات');
        $sent = $this->lastSent($club)['interactive'];
        $this->assertSame('button', $sent['type']);
        $this->assertSame([['id' => 'a:plan:'.$plan->id, 'title' => 'الشهرية']], array_column($sent['action']['buttons'], 'reply'));
        $this->assertStringContainsString('25.000', $sent['body']['text']);

        $this->tap('a:plan:'.$plan->id, 'الشهرية');
        $this->assertContains('a:buy:'.$plan->id, array_column(array_column($this->lastSent($club)['interactive']['action']['buttons'], 'reply'), 'id'));

        // A new number: her name, here in the chat (WhatsAppSignupTest goes on from there).
        $this->tap('a:buy:'.$plan->id, 'اشتركي الآن');
        $sent = $this->lastSent($club);
        $this->assertSame('text', $sent['type']);
        $this->assertStringContainsString('اكتبي اسمك الكامل', $sent['body']);
        $this->assertStringContainsString('الشهرية', $sent['body']);
        $this->asTenant($club, function () use ($plan) {
            $this->assertSame(0, Member::count(), 'nobody is registered before she confirms her name');
            $this->assertSame(0, MembershipCheckout::count());
            $this->assertSame(['step' => 'name', 'item' => 'plan:'.$plan->id], array_intersect_key(Conversation::sole()->assistant, ['step' => 1, 'item' => 1]));
        });
    }

    public function test_gifting_from_the_chat_opens_the_items_gift_page_in_her_language_and_every_link_is_in_it(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهري الشامل', 'name_en' => 'Monthly All-in', 'price' => 30, 'is_public' => true]);
        $kept = $this->plan($club, ['name' => 'يومي', 'price' => 3, 'is_public' => true, 'giftable' => false]);
        $package = $this->asTenant($club, fn () => PtPackage::create(['name' => 'التغذية العامة', 'service' => 'nutrition', 'sessions_count' => 0, 'price' => 2]));

        $this->say('مرحبا');
        $this->tap('a:lang:ar', 'عربي');
        $this->assertSame('الباقات والإهداء', $this->lastSent($club)['interactive']['action']['buttons'][0]['reply']['title']);
        $this->tap('a:subscribe', 'الباقات والإهداء');
        $rows = $this->lastSent($club)['interactive']['action']['sections'][0]['rows'];
        $this->assertSame('a:gifts', end($rows)['id']);

        // Only what the club offers as a gift.
        $this->tap('a:gifts', 'إهداء');
        $ids = array_column($this->lastSent($club)['interactive']['action']['sections'][0]['rows'], 'id');
        $this->assertEqualsCanonicalizing(['a:gift:plan:'.$plan->id, 'a:gift:pkg:'.$package->id], $ids);

        $this->tap('a:gift:plan:'.$plan->id, 'الشهري الشامل');
        $sent = $this->lastSent($club);
        $this->assertSame('cta_url', $sent['interactive']['type']);
        $this->assertSame('إهداء الآن', $sent['interactive']['action']['parameters']['display_text']);
        $this->assertStringContainsString('30.000', $sent['body']);
        $url = $sent['interactive']['action']['parameters']['url'];
        $this->assertStringEndsWith('/c/'.$club->slug.'/gift/plan/'.$plan->id, $url);
        $this->get(parse_url($url, PHP_URL_PATH))->assertOk();

        // On the card: «إهداء» for a giftable item, «باقة أخرى» for the rest.
        $this->tap('a:plan:'.$plan->id, 'الشهري الشامل');
        $this->assertSame(['a:buy:'.$plan->id, 'a:gift:plan:'.$plan->id, 'a:menu'], array_column(array_column($this->lastSent($club)['interactive']['action']['buttons'], 'reply'), 'id'));
        $this->tap('a:plan:'.$kept->id, 'يومي');
        $this->assertSame(['a:buy:'.$kept->id, 'a:cat:regular', 'a:menu'], array_column(array_column($this->lastSent($club)['interactive']['action']['buttons'], 'reply'), 'id'));
        $this->tap('a:gift:plan:'.$kept->id, 'يومي'); // an old button of an item no longer giftable: the list again
        $this->assertSame('list', $this->lastSent($club)['interactive']['type']);

        // In Urdu: the package's gift page, the timetable and the payment page open in Urdu.
        $this->say('زبان');
        $this->tap('a:lang:ur', 'اردو');
        $this->tap('a:gift:pkg:'.$package->id, 'التغذية العامة');
        $url = $this->lastSent($club)['interactive']['action']['parameters']['url'];
        $this->assertStringEndsWith('/c/'.$club->slug.'/ur/gift/package/'.$package->id, $url);
        $this->get(parse_url($url, PHP_URL_PATH))->assertOk();
        $this->assertSame('ابھی تحفہ دیں', $this->lastSent($club)['interactive']['action']['parameters']['display_text']);
        $this->tap('a:schedule', 'کلاسوں کا شیڈول');
        $this->assertStringContainsString('/c/'.$club->slug.'/ur/', $this->lastSent($club)['interactive']['action']['parameters']['url']);
        $member = $this->member($club, ['phone' => self::PHONE]);
        $this->tap('a:buy:'.$plan->id, 'ابھی رکنیت لیں');
        $pay = $this->lastSent($club)['interactive']['action']['parameters']['url'];
        $this->assertStringContainsString('/c/'.$club->slug.'/ur/', $pay);
        $this->get(parse_url($pay, PHP_URL_PATH))->assertOk();
    }

    public function test_an_urdu_greeting_opens_the_menu(): void
    {
        foreach (['السلام علیکم', 'السلام علیکم ورحمۃ اللہ', 'AOA', 'Assalam o Alaikum'] as $greeting) {
            $this->assertTrue(WhatsAppAssistant::isMenuWord($greeting), $greeting);
        }
    }

    public function test_a_chat_left_waiting_for_her_name_before_this_change_goes_on_to_confirm_it(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $this->say('مرحبا');
        // A chat the assistant asked for her name before 2026-12-05 kept the plan's id only.
        $this->asTenant($club, fn () => Conversation::sole()->forceFill(['assistant' => ['lang' => 'ar', 'step' => 'name', 'plan' => $plan->id, 'at' => now()->toIso8601String()]])->save());

        $this->say('سارة');

        $sent = $this->lastSent($club)['interactive'];
        $this->assertSame(['a:confirm', 'a:rename'], array_column(array_column($sent['action']['buttons'], 'reply'), 'id'));
        $this->assertStringContainsString('سارة', $sent['body']['text']);
        $this->asTenant($club, fn () => $this->assertSame(0, Member::count()));
    }

    public function test_with_sign_up_closed_it_hands_the_chat_to_the_team(): void
    {
        $club = $this->assistantClub();
        $club->forceFill(['settings' => array_replace($club->settings ?? [], ['member_signup_enabled' => false])])->save();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);

        $this->say('مرحبا');
        $this->tap('a:lang:ar', 'عربي');
        $this->tap('a:buy:'.$plan->id, 'اشتركي الآن');

        $sent = $this->lastSent($club);
        $this->assertSame('text', $sent['type']);
        $this->assertStringContainsString('سيتواصل معكِ فريقنا', $sent['body']);
        $this->asTenant($club, fn () => $this->assertTrue(Conversation::sole()->assistant_paused_until->isFuture()));
    }

    public function test_an_english_chat_is_asked_her_name_in_english(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'name_en' => 'Monthly', 'price' => 25, 'is_public' => true]);

        $this->say('hi');
        $this->tap('a:lang:en', 'English');
        $this->tap('a:buy:'.$plan->id, 'Subscribe now');

        $sent = $this->lastSent($club);
        $this->assertStringContainsString('type your full name', $sent['body']);
        $this->assertStringContainsString('Monthly', $sent['body']);
    }

    public function test_in_urdu_the_chat_is_in_urdu_her_file_keeps_urdu_and_the_language_word_brings_the_choice_back(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'name_en' => 'Monthly', 'price' => 25, 'is_public' => true]);

        $this->say('hi');
        $this->assertStringContainsString('اپنی پسندیدہ زبان منتخب کریں', $this->lastSent($club)['body']);
        $this->tap('a:lang:ur', 'اردو');
        $menu = $this->lastSent($club);
        $this->assertStringContainsString('آج ہم آپ کی کیا مدد', $menu['body']);
        $this->assertSame(['پیکجز اور تحائف', 'کلب کی معلومات', 'عملے سے بات کریں'], array_column(array_column($menu['interactive']['action']['buttons'], 'reply'), 'title'));

        $this->tap('a:buy:'.$plan->id, 'ابھی رکنیت لیں');
        $this->assertStringContainsString('اپنا پورا نام', $this->lastSent($club)['body']);
        $this->assertStringContainsString('Monthly', $this->lastSent($club)['body'], 'no Urdu name: the English one');
        $this->say('Ayesha Khan');
        $this->tap('a:confirm', 'تصدیق');
        $this->asTenant($club, fn () => $this->assertSame(['ur', 'en'], [Member::sole()->message_language, Member::sole()->messageLanguage()]));

        // A chat that chose before: every typed message starts with the language again (owner's decision, 2026-12-15);
        // «القائمة الرئيسية» inside the chat is the menu in her language.
        $this->say('مرحبا');
        $this->assertSame('a:lang:ar', $this->lastSent($club)['interactive']['action']['buttons'][0]['reply']['id']);
        $this->tap('a:menu', 'مین مینو');
        $this->assertStringContainsString('آج ہم آپ کی کیا مدد', $this->lastSent($club)['body']);
        foreach (['اللغة', 'Language', 'زبان'] as $word) {
            $this->say($word);
            $this->assertSame(['a:lang:ar', 'a:lang:en', 'a:lang:ur'], array_column(array_column($this->lastSent($club)['interactive']['action']['buttons'], 'reply'), 'id'), $word);
        }
        $this->tap('a:lang:ar', 'عربي');
        $this->assertStringContainsString('كيف نقدر نساعدك', $this->lastSent($club)['body']);
    }

    public function test_a_member_renews_straight_to_the_payment_link_in_her_language(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'name_en' => 'Monthly', 'price' => 25, 'is_public' => true]);
        $member = $this->member($club, ['phone' => self::PHONE]);
        $this->activeMembership($club, $member, $plan);

        $this->say('hi');
        $this->tap('a:lang:en', 'English');
        $this->assertStringContainsString('How can we help', $this->lastSent($club)['body']);
        $this->tap('a:buy:'.$plan->id, 'Subscribe now');

        $sent = $this->lastSent($club);
        $this->assertSame('cta_url', $sent['interactive']['type']);
        $this->assertSame('Pay now', $sent['interactive']['action']['parameters']['display_text']);
        $this->assertStringContainsString('Monthly', $sent['body']);
        $this->asTenant($club, fn () => $this->assertSame('renewal', MembershipCheckout::sole()->kind));
    }

    public function test_more_than_three_plans_come_as_a_list(): void
    {
        $club = $this->assistantClub();
        foreach (['أ', 'ب', 'ج', 'د'] as $i => $name) {
            $this->plan($club, ['name' => 'باقة '.$name, 'price' => 10 + $i, 'is_public' => true]);
        }
        $this->say('مرحبا');
        $this->tap('a:lang:ar', 'عربي');
        $this->tap('a:subscribe', 'الباقات والإهداء');
        $this->tap('a:cat:regular', 'اشتراكات');
        $sent = $this->lastSent($club)['interactive'];
        $this->assertSame('list', $sent['type']);
        $this->assertCount(4, $sent['action']['sections'][0]['rows']);
    }

    public function test_it_is_quiet_when_off_while_a_person_answers_and_after_she_asks_for_the_team(): void
    {
        $off = $this->assistantClub(false);
        $this->say('مرحبا');
        $this->assertSame(0, $this->asTenant($off, fn () => Message::where('direction', 'outbound')->count()));
    }

    public function test_a_persons_reply_or_talk_to_the_team_keeps_it_quiet(): void
    {
        $club = $this->assistantClub();
        $this->say('مرحبا');
        $this->tap('a:lang:ar', 'عربي');
        $this->tap('a:human', 'التحدث مع موظفة');
        $count = $this->asTenant($club, fn () => Message::where('direction', 'outbound')->count());
        $this->say('متى تفتحون؟');
        $this->assertSame($count, $this->asTenant($club, fn () => Message::where('direction', 'outbound')->count()), 'quiet: a person will answer');

        // Staff answering from the panel quiets it too.
        $this->asTenant($club, fn () => Conversation::query()->update(['assistant_paused_until' => null]));
        $this->actingAs($this->owner($club));
        $this->asTenant($club, fn () => app(WhatsAppService::class)->reply(Conversation::sole(), 'أهلًا، نفتح 6 صباحًا'));
        auth()->logout();
        $count = $this->asTenant($club, fn () => Message::where('direction', 'outbound')->count());
        $this->say('شكرًا');
        $this->assertSame($count, $this->asTenant($club, fn () => Message::where('direction', 'outbound')->count()));
    }
}
