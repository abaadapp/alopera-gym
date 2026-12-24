<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\MemberNote;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Messaging\Models\AutoReply;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Subscribing from WhatsApp (owner's request, 2026-12-11): the website's catalogue in the chat — its groups, their
 * items, an item's card — then her name in the chat if she is new, and the website's payment page. Nothing is sold or
 * activated before the money; a greeting or a digit opens the menu even where a keyword auto-reply has the word.
 */
class WhatsAppSignupTest extends TestCase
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

    /** @param array<string, mixed> $attributes */
    private function package(Tenant $club, array $attributes): PtPackage
    {
        return $this->asTenant($club, fn () => PtPackage::create($attributes + ['sessions_count' => 4, 'price' => 40]));
    }

    /** @param array<string, mixed> $message */
    private function receive(array $message): TestResponse
    {
        static $n = 0;
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA-1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => 'PNID-1'],
            'contacts' => [['wa_id' => self::PHONE, 'profile' => ['name' => 'Sara']]],
            'messages' => [['from' => self::PHONE, 'id' => 'wamid.SIGN'.(++$n), 'timestamp' => (string) now()->timestamp] + $message],
        ]]]]]];
        $body = json_encode($payload);

        return $this->call('POST', route('webhooks.whatsapp'), [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'), 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
    }

    private function say(string $text): TestResponse
    {
        return $this->receive(['type' => 'text', 'text' => ['body' => $text]]);
    }

    private function tap(string $id, string $kind = 'button_reply'): TestResponse
    {
        return $this->receive(['type' => 'interactive', 'interactive' => ['type' => $kind, $kind => ['id' => $id, 'title' => 'x']]]);
    }

    /** @return array{type: string, body: string, interactive: array<string, mixed>|null} */
    private function lastSent(Tenant $club): array
    {
        $message = $this->asTenant($club, fn () => Message::where('direction', 'outbound')->latest('id')->firstOrFail());

        return ['type' => $message->type, 'body' => (string) $message->body, 'interactive' => $message->template_params];
    }

    /** @return list<string> the ids of the last message's buttons or list rows */
    private function choices(Tenant $club): array
    {
        $interactive = $this->lastSent($club)['interactive'];

        return $interactive['type'] === 'list'
            ? array_column($interactive['action']['sections'][0]['rows'], 'id')
            : array_column(array_column($interactive['action']['buttons'], 'reply'), 'id');
    }

    private function start(string $lang = 'ar'): void
    {
        $this->say('مرحبا');
        $this->tap('a:lang:'.$lang);
    }

    public function test_the_catalogue_is_the_websites_groups_with_something_on_sale(): void
    {
        $club = $this->assistantClub();
        $regular = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $ended = $this->plan($club, ['name' => 'عرض انتهى', 'category' => 'offer', 'price' => 15, 'is_public' => true, 'offer_ends_on' => today()->subDay()]);
        $training = $this->package($club, ['name' => 'تدريب 8', 'sessions_count' => 8, 'price' => 80]);
        $nutrition = $this->package($club, ['name' => 'ذهبية', 'service' => 'nutrition', 'sessions_count' => 2, 'price' => '30', 'validity_days' => null, 'validity_months' => 3,
            'whatsapp_group' => true, 'features' => ['خطة غذائية أسبوعية']]);
        $this->package($club, ['name' => 'مخفية', 'service' => 'nutrition', 'is_public' => false]);
        $this->package($club, ['name' => 'موقوفة', 'is_active' => false]);

        $this->start();
        $this->tap('a:subscribe');

        // The offers' group has nothing inside its window: it is not listed.
        $sent = $this->lastSent($club)['interactive'];
        $this->assertSame('list', $sent['type']);
        $this->assertSame(['a:cat:regular', 'a:cat:training', 'a:cat:nutrition', 'a:gifts'], $this->choices($club));
        $this->assertSame('اشتراكات اللياقة', $sent['action']['sections'][0]['rows'][0]['title'], 'cut at a word to fit');
        $this->assertStringContainsString('اشتراكات اللياقة والأجهزة', $sent['action']['sections'][0]['rows'][0]['description']);
        $this->assertStringContainsString('25.000', $sent['action']['sections'][0]['rows'][0]['description']);

        $this->tap('a:cat:nutrition', 'list_reply');
        $this->assertSame(['a:pkg:'.$nutrition->id], $this->choices($club));

        $this->tap('a:pkg:'.$nutrition->id);
        $card = $this->lastSent($club)['interactive'];
        $this->assertSame(['a:buypkg:'.$nutrition->id, 'a:gift:pkg:'.$nutrition->id, 'a:menu'], $this->choices($club));
        foreach (['ذهبية', '30.000', 'جلسات المتابعة: جلستان', 'مدة المتابعة: 3 أشهر', '✓ خطة غذائية أسبوعية', 'مجموعة واتساب'] as $text) {
            $this->assertStringContainsString($text, $card['body']['text']);
        }

        $this->tap('a:cat:training');
        $this->assertSame(['a:pkg:'.$training->id], $this->choices($club));
        $this->tap('a:plan:'.$ended->id);
        $this->assertSame('list', $this->lastSent($club)['interactive']['type'], 'an ended offer has no card: the groups again');

        // An offer inside its window: its group, and its last day on the card.
        $offer = $this->plan($club, ['name' => 'عرض الافتتاح', 'category' => 'offer', 'price' => 19, 'is_public' => true, 'offer_ends_on' => today()->addDays(5)]);
        $this->tap('a:subscribe');
        $this->assertSame(['a:cat:regular', 'a:cat:offer', 'a:cat:training', 'a:cat:nutrition', 'a:gifts'], $this->choices($club));
        $this->tap('a:plan:'.$offer->id);
        $this->assertStringContainsString('العرض حتى '.today()->addDays(5)->format('Y-m-d'), $this->lastSent($club)['body']);
        $this->assertSame(['a:buy:'.$offer->id, 'a:gift:plan:'.$offer->id, 'a:menu'], $this->choices($club));
        $this->assertNotNull($regular);

        // With its first day too: «من … إلى …».
        $this->asTenant($club, fn () => $offer->forceFill(['offer_starts_on' => today()->subDay()])->save());
        $this->tap('a:subscribe');
        $this->tap('a:plan:'.$offer->id);
        $this->assertStringContainsString('العرض من '.today()->subDay()->format('Y-m-d').' إلى '.today()->addDays(5)->format('Y-m-d'), $this->lastSent($club)['body']);
    }

    public function test_with_the_clubs_catalogue_the_training_package_is_offered_and_sold_in_the_chat(): void
    {
        // The club's catalogue at opening (2026-12-16): five plans, three offers with no end, one training package, five
        // nutrition ones. «التدريب الشخصي» is a section of its own, and its package is bought from the chat.
        $club = $this->assistantClub();
        foreach (['الساعة', 'اليوم', 'الأسبوع', 'الشهري الشامل', 'الأجهزة الشهري'] as $i => $name) {
            $this->plan($club, ['name' => $name, 'price' => 2 + $i, 'is_public' => true, 'sort' => $i]);
        }
        foreach (['الفيروزية', 'الزمردية', 'الماسية'] as $i => $name) {
            $this->plan($club, ['name' => $name, 'price' => 60 + $i, 'is_public' => true, 'category' => 'offer']);
        }
        $training = $this->package($club, ['name' => 'باقة التدريب الشخصي', 'sessions_count' => 12, 'price' => 100]);
        foreach (['العامة', 'البرونزية', 'الفضية', 'الذهبية', 'الشاملة'] as $name) {
            $this->package($club, ['name' => 'الباقة '.$name, 'service' => 'nutrition', 'price' => 10]);
        }

        $this->start();
        $this->tap('a:subscribe');
        $this->assertSame(['a:cat:regular', 'a:cat:offer', 'a:cat:training', 'a:cat:nutrition', 'a:gifts'], $this->choices($club));
        $this->tap('a:cat:training');
        $this->assertSame(['a:pkg:'.$training->id], $this->choices($club));
        $this->tap('a:pkg:'.$training->id);
        $this->assertContains('a:buypkg:'.$training->id, $this->choices($club));
        $this->tap('a:buypkg:'.$training->id);
        $this->assertStringContainsString('اكتبي اسمك الكامل', $this->lastSent($club)['body']);
    }

    public function test_a_group_of_more_than_ten_is_paged_with_more(): void
    {
        $club = $this->assistantClub();
        foreach (range(1, 12) as $i) {
            $this->plan($club, ['name' => 'باقة '.$i, 'price' => 10 + $i, 'is_public' => true, 'sort' => $i]);
        }
        $this->start();
        $this->tap('a:subscribe');
        $this->assertSame(['a:cat:regular', 'a:gifts'], $this->choices($club), 'one section and gifting: the list, not the section');
        $this->tap('a:cat:regular');

        $rows = $this->choices($club);
        $this->assertCount(10, $rows);
        $this->assertSame('a:cat:regular:2', $rows[9]);

        $this->tap('a:cat:regular:2', 'list_reply');
        $this->assertCount(3, $this->choices($club));
        $this->assertNotContains('a:cat:regular:3', $this->choices($club));
    }

    public function test_a_new_number_writes_her_name_confirms_it_and_gets_the_payment_page(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $this->start();
        $this->tap('a:buy:'.$plan->id);
        $this->assertStringContainsString('اكتبي اسمك الكامل', $this->lastSent($club)['body']);

        // Not a name: asked again, with a hint.
        $this->say('12345');
        $this->assertStringContainsString('بالحروف فقط', $this->lastSent($club)['body']);
        $this->say('س');
        $this->assertStringContainsString('بالحروف فقط', $this->lastSent($club)['body']);

        $this->say('  سارة   أحمد البلوشي ');
        $this->assertSame(['a:confirm', 'a:rename'], $this->choices($club));
        $this->assertStringContainsString('سارة أحمد البلوشي', $this->lastSent($club)['body']);
        $this->asTenant($club, fn () => $this->assertSame(0, Member::count(), 'nothing until she confirms'));

        $this->tap('a:confirm');

        $this->asTenant($club, function () use ($plan) {
            $member = Member::sole();
            $this->assertSame('سارة أحمد البلوشي', $member->full_name);
            $this->assertSame(self::PHONE, $member->phone);
            $this->assertSame('whatsapp', $member->source);
            $this->assertTrue((bool) $member->whatsapp_opt_in);
            $this->assertFalse((bool) $member->marketing_opt_in);
            $this->assertSame($member->id, Conversation::sole()->member_id);
            $this->assertStringContainsString('سجّلت عبر واتساب — بانتظار الدفع', MemberNote::where('member_id', $member->id)->sole()->body);

            $checkout = MembershipCheckout::sole();
            $this->assertSame([$plan->id, 'whatsapp', MembershipCheckout::OPEN, 'new'], [$checkout->membership_plan_id, $checkout->channel, $checkout->status, $checkout->kind]);
            $this->assertSame(0, Membership::count(), 'nothing is sold before the money');
            $this->assertSame(0, Invoice::count(), 'no issued invoice: a hidden draft until paid');

            $sent = Message::where('direction', 'outbound')->latest('id')->firstOrFail();
            $this->assertSame('cta_url', $sent->template_params['type']);
            $this->assertSame('ادفعي الآن', $sent->template_params['action']['parameters']['display_text']);
            $this->assertStringContainsString('/pay/checkout/'.$checkout->token, $sent->template_params['action']['parameters']['url']);
            $this->assertStringContainsString('25.000', $sent->body);
            $this->assertStringContainsString('سارة', $sent->body);
        });
    }

    public function test_she_can_correct_her_name_and_a_menu_word_while_asked_opens_the_menu(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'Monthly', 'price' => 25, 'is_public' => true]);
        $this->start('en');
        $this->tap('a:buy:'.$plan->id);
        $this->say('Sara');
        $this->tap('a:rename');
        $this->assertStringContainsString('type your full name', $this->lastSent($club)['body']);
        $this->say('Sara Ahmed');
        $this->assertStringContainsString('Sara Ahmed', $this->lastSent($club)['body']);

        // «القائمة» is not a name: the languages first, and the wait for her name is over.
        $this->say('القائمة');
        $this->assertSame(['a:lang:ar', 'a:lang:en', 'a:lang:ur'], $this->choices($club));
        $this->say('Layla Said');
        $this->assertSame(['a:lang:ar', 'a:lang:en', 'a:lang:ur'], $this->choices($club));
        $this->asTenant($club, fn () => $this->assertSame(0, Member::count()));
    }

    public function test_an_existing_member_goes_straight_to_the_payment_page(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $this->member($club, ['phone' => self::PHONE, 'full_name' => 'Huda Salim']);
        $this->start();
        $this->tap('a:buy:'.$plan->id);

        $sent = $this->lastSent($club);
        $this->assertSame('cta_url', $sent['interactive']['type']);
        $this->assertStringContainsString('Huda', $sent['body']);
        $this->asTenant($club, fn () => $this->assertSame(1, Member::count()));
    }

    public function test_tapping_buy_again_reuses_the_unpaid_checkout(): void
    {
        $club = $this->assistantClub();
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25, 'is_public' => true]);
        $this->member($club, ['phone' => self::PHONE]);
        $this->start();
        $this->tap('a:buy:'.$plan->id);
        $first = $this->lastSent($club)['interactive']['action']['parameters']['url'];
        $this->tap('a:buy:'.$plan->id);

        $this->assertSame($first, $this->lastSent($club)['interactive']['action']['parameters']['url']);
        $this->asTenant($club, function () {
            $this->assertSame(1, MembershipCheckout::count());
            $this->assertSame(1, Invoice::withoutGlobalScope('issued')->count());
        });
    }

    public function test_a_package_is_an_invoice_with_the_package_pending_and_paying_it_activates_it(): void
    {
        $club = $this->assistantClub();
        $package = $this->package($club, ['name' => 'فضية', 'service' => 'nutrition', 'sessions_count' => 2, 'price' => '30']);
        $this->start();
        $this->tap('a:buypkg:'.$package->id);
        $this->say('ليلى سعيد');
        $this->tap('a:confirm');

        $invoice = $this->asTenant($club, function () use ($package) {
            $subscription = PtSubscription::sole();
            $this->assertSame([$package->id, PtSubscription::PENDING], [$subscription->pt_package_id, $subscription->status]);
            $invoice = Invoice::sole();
            $this->assertSame($invoice->id, $subscription->invoice_id);
            $this->assertSame('30.000', (string) $invoice->total);
            $this->assertTrue($invoice->isOpen());

            return $invoice;
        });
        $sent = $this->lastSent($club);
        $this->assertSame('cta_url', $sent['interactive']['type']);
        $this->assertStringContainsString('/pay/'.$invoice->public_token, $sent['interactive']['action']['parameters']['url']);
        $this->assertStringContainsString('30.000', $sent['body']);

        // Again: the same unpaid invoice, not a second one.
        $this->tap('a:buypkg:'.$package->id);
        $this->assertStringContainsString('/pay/'.$invoice->public_token, $this->lastSent($club)['interactive']['action']['parameters']['url']);
        $this->asTenant($club, fn () => $this->assertSame([1, 1], [Invoice::count(), PtSubscription::count()]));

        // Paid (as Paymob's confirmed money is recorded): ActivatePaidItems activates it.
        $this->asTenant($club, function () use ($invoice) {
            app(PaymentService::class)->recordGatewayPayment($invoice->refresh(), '30.000', 'paymob', 'tx-wa-1');
            $this->assertSame(PtSubscription::ACTIVE, PtSubscription::sole()->status);
        });
    }

    public function test_greetings_and_digits_open_the_menu_before_keyword_auto_replies(): void
    {
        $club = $this->assistantClub();
        $this->asTenant($club, function () {
            AutoReply::create(['keyword' => 'مرحبا', 'reply' => 'أهلًا! اكتبي 1 للأسعار']);
            AutoReply::create(['keyword' => '1', 'match_type' => 'exact', 'reply' => 'الأسعار: ...']);
            AutoReply::create(['keyword' => 'الأسعار', 'reply' => 'أسعارنا على الموقع']);
        });

        $this->say('مرحبا!');
        $this->assertSame(['a:lang:ar', 'a:lang:en', 'a:lang:ur'], $this->choices($club));
        $this->tap('a:lang:ar');
        $this->say('١');
        $this->assertSame(['a:lang:ar', 'a:lang:en', 'a:lang:ur'], $this->choices($club));
        $this->say('1');
        $this->assertSame(['a:lang:ar', 'a:lang:en', 'a:lang:ur'], $this->choices($club));

        // Another keyword keeps its auto-reply.
        $this->say('كم الأسعار؟');
        $this->assertSame('أسعارنا على الموقع', $this->lastSent($club)['body']);
        $this->asTenant($club, fn () => $this->assertSame([0, 0, 1], AutoReply::orderBy('id')->pluck('hits')->all()));
    }

    public function test_with_the_assistant_off_the_auto_reply_answers_the_greeting(): void
    {
        $club = $this->assistantClub(false);
        $this->asTenant($club, fn () => AutoReply::create(['keyword' => 'مرحبا', 'reply' => 'أهلًا بكِ']));

        $this->say('مرحبا');

        $this->assertSame('أهلًا بكِ', $this->lastSent($club)['body']);
    }
}
