<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\MemberNotifier;
use App\Modules\Messaging\Services\MessageGuide;
use App\Modules\Messaging\Services\MetaTemplates;
use App\Modules\Messaging\Services\TemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The texts submitted to Meta (owner's request, 2026-12-10): every one Meta takes as it is, the Arabic ones written to a
 * woman (the members and the staff are women), «اشتراك» not «عضوية», and a count of days worded as Arabic says it.
 * A draft still holding the earlier default takes the new text; an edited, pending or approved one is never touched,
 * and one approved with «{{n}} يوم» keeps getting the bare number it was approved with.
 */
class WhatsAppTextsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function connect(Tenant $club): void
    {
        $this->asTenant($club, function () {
            TemplateCatalog::seedDefaults();
            MessageTemplate::query()->update(['status' => 'approved']);
            TenantIntegration::create(['provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-T',
                'credentials' => ['phone_number_id' => 'PNID-T', 'access_token' => 'x'], 'settings' => ['vendor' => 'meta']]);
        });
    }

    public function test_every_default_text_is_one_meta_accepts_and_every_value_has_an_example(): void
    {
        foreach (TemplateCatalog::EVENTS as $key => $event) {
            MetaTemplates::check(new MessageTemplate(['key' => $key, 'variables' => $event['variables']]), $event['body']);
            $this->assertArrayHasKey($key, MessageGuide::MESSAGES, $key.' is explained on the messages page');
            $this->assertArrayHasKey(MessageGuide::MESSAGES[$key]['group'], MessageGuide::GROUPS, $key);
            foreach ($event['variables'] as $name) {
                $this->assertArrayHasKey($name, MessageGuide::VALUES, $key.': '.$name.' has a name and an example');
            }
            // A text changed since a club may have stored it: its untouched draft takes the new one.
            foreach ($event['previous_bodies'] ?? [] as $old) {
                $this->assertTrue($event['refresh_draft'] ?? false, $key);
                $this->assertNotSame($old, $event['body'], $key);
            }
        }
    }

    public function test_the_arabic_texts_speak_to_a_woman_and_say_subscription(): void
    {
        // Forms that address a man, or the old word for a subscription, in what members and staff read.
        $masculine = '/(?<![\p{L}\x{064B}-\x{0652}])(عُد|تواصل مع|يمكنك(?!ِ)|لك(?![ِ\p{L}])|نراك(?!ِ)|حجزك(?!ِ)|اشتراكك(?!ِ)|دفعتك(?!ِ)|تحويلك(?!ِ)|راجع |عضوي)/u';
        foreach (TemplateCatalog::EVENTS as $key => $event) {
            if (($event['language'] ?? 'ar') !== 'ar' || str_starts_with($key, 'gift_received')) {
                continue; // the gift texts are the client's own words, already to a woman (تستحقين، أهداكِ)
            }
            $this->assertDoesNotMatchRegularExpression($masculine, $event['body'], $key);
            $this->assertStringNotContainsString(' يوم)', $event['body'], $key.': a count of days is sent worded');
        }
        $this->assertStringContainsString('ستحتاجينه', TemplateCatalog::EVENTS['member_welcome']['body']);
        // Service messages stay strictly about the member's account: no «we miss you» outside the marketing follow-up.
        foreach (TemplateCatalog::EVENTS as $key => $event) {
            if ($event['category'] === 'utility') {
                $this->assertStringNotContainsString('اشتقنا', $event['body'], $key);
            }
        }
        $this->assertStringContainsString('اشتقنا لكِ', TemplateCatalog::EVENTS['membership_followup']['body']);
    }

    public function test_an_untouched_draft_takes_the_new_text_and_an_edited_or_approved_one_is_kept(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            TemplateCatalog::seedDefaults();
            $old = TemplateCatalog::EVENTS['membership_expiring']['previous_bodies'];
            MessageTemplate::where('key', 'membership_expiring')->update(['body' => end($old), 'status' => 'draft']);
            MessageTemplate::where('key', 'booking_confirmed')->update(['body' => 'نصّي الخاص {{1}} {{2}} {{3}} {{4}} شكرًا', 'status' => 'draft']);
            MessageTemplate::where('key', 'class_reminder')->update(['body' => TemplateCatalog::EVENTS['class_reminder']['previous_bodies'][0], 'status' => 'approved']);

            TemplateCatalog::seedDefaults();

            $this->assertSame(TemplateCatalog::EVENTS['membership_expiring']['body'], MessageTemplate::where('key', 'membership_expiring')->value('body'));
            $this->assertSame('نصّي الخاص {{1}} {{2}} {{3}} {{4}} شكرًا', MessageTemplate::where('key', 'booking_confirmed')->value('body'));
            $this->assertSame(TemplateCatalog::EVENTS['class_reminder']['previous_bodies'][0], MessageTemplate::where('key', 'class_reminder')->value('body'));
        });
    }

    public function test_a_count_of_days_is_sent_worded_unless_the_approved_text_still_says_يوم_after_it(): void
    {
        $club = $this->club();
        $this->connect($club);
        $member = $this->member($club, ['full_name' => 'Huda Salim']);
        $membership = $this->activeMembership($club, $member);

        $this->asTenant($club, function () use ($membership) {
            $notifier = app(MemberNotifier::class);
            $notifier->membershipExpiring($membership, 3);
            $message = Message::where('template_key', 'membership_expiring')->sole();
            $this->assertSame('3 أيام', $message->template_params[3]);
            $this->assertStringContainsString('(بعد 3 أيام)', $message->body);

            // Approved by Meta with the earlier text: it gets the number it was approved with, never «3 أيام يوم».
            MessageTemplate::where('key', 'membership_expiring')->update(['body' => 'تذكير يا {{1}}: اشتراكك في {{2}} ينتهي بتاريخ {{3}} (بعد {{4}} يوم). للتجديد: {{5}}']);
            $notifier->membershipExpiring($membership, 2);
            $this->assertSame('2', Message::where('dedupe_key', 'expiring:'.$membership->id.':2')->sole()->template_params[3]);
        });
    }

    public function test_the_dues_reminders_word_their_days(): void
    {
        $club = $this->club();
        $this->connect($club);
        $member = $this->member($club);
        $this->asTenant($club, function () use ($member, $club) {
            $membership = app(MembershipService::class)->sell($member, $this->plan($club));
            $invoice = Invoice::findOrFail($membership->invoice_id);
            $invoice->forceFill(['due_date' => today()->subDays(11)])->save();

            app(MemberNotifier::class)->duesReminder($invoice, 'overdue', 11);
            $message = Message::where('template_key', 'invoice_overdue')->sole();
            $this->assertSame('11 يومًا', $message->template_params[4]);
            $this->assertStringContainsString('متأخرة منذ 11 يومًا', $message->body);

            app(MemberNotifier::class)->duesReminder($invoice, 'before', 2);
            $this->assertStringContainsString('(بعد يومين)', Message::where('template_key', 'invoice_due_soon')->sole()->body);
        });
    }
}
