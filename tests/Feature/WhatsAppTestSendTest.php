<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\MessageGuide;
use App\Modules\Messaging\Services\TemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «إرسال تجربة» on «الإعدادات ← رسائل الواتساب» (owner's trial, 2026-12-10): an approved message sent with its example
 * values to a number staff type, through WhatsAppService (queued after commit, sent by the worker), audited, limited,
 * never touching a member, a chat or anyone's consent. The development driver is on: nothing leaves.
 */
class WhatsAppTestSendTest extends TestCase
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
            MessageTemplate::query()->update(['status' => 'approved', 'meta_synced_at' => now()]);
            TenantIntegration::create(['provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-TS',
                'credentials' => ['phone_number_id' => 'PNID-TS', 'access_token' => 'x'], 'settings' => ['vendor' => 'meta']]);
        });
    }

    private function template(Tenant $club, string $key): MessageTemplate
    {
        return $this->asTenant($club, fn () => MessageTemplate::where('key', $key)->firstOrFail());
    }

    public function test_an_approved_message_is_sent_with_its_examples_and_audited(): void
    {
        $club = $this->club();
        $this->connect($club);
        $owner = $this->owner($club);
        $template = $this->template($club, 'membership_expiring');
        // A chat with that number exists: the trial neither shows in it nor changes it.
        $chat = $this->asTenant($club, fn () => Conversation::create(['phone' => '96891234567', 'status' => 'open', 'unread_count' => 2]));

        $this->actingAs($owner)->post(route('club.settings.whatsapp-messages.test', $template), ['phone' => '9123 4567'])
            ->assertSessionHasNoErrors()->assertSessionHas('test_message');

        $this->asTenant($club, function () use ($template, $owner, $chat) {
            $message = Message::where('template_key', 'membership_expiring')->sole();
            $this->assertSame('96891234567', $message->to_phone);
            $this->assertNull($message->member_id);
            $this->assertNull($message->conversation_id);
            $this->assertStringStartsWith('test:', (string) $message->dedupe_key);
            $this->assertSame($owner->id, $message->sent_by);
            $this->assertSame(array_map(fn ($v) => MessageGuide::value($v)[1], $template->variables), $message->template_params);
            // The worker ran it (sync queue): the development driver answered.
            $this->assertSame(Message::SENT, $message->fresh()->status);
            $this->assertSame(2, $chat->fresh()->unread_count);
            $this->assertNull($chat->fresh()->last_message_at);
            $this->assertDatabaseHas('audit_logs', ['event' => 'whatsapp.template_test_sent', 'subject_id' => $template->id]);
        });

        // Its state is read back for the page (queued, sent, failed with WhatsApp's reason).
        $id = $this->asTenant($club, fn () => Message::sole()->id);
        $this->actingAs($owner)->getJson(route('club.settings.whatsapp-messages.test-status', $id))->assertOk()
            ->assertJson(['status' => Message::SENT, 'logged' => true]);
    }

    public function test_only_an_approved_message_to_a_mobile_number_by_whoever_manages_messages(): void
    {
        $club = $this->club();
        $this->connect($club);
        $owner = $this->owner($club);
        $template = $this->template($club, 'booking_confirmed');

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.settings.whatsapp-messages.test', $template), ['phone' => '91234567'])->assertForbidden();
        $this->actingAs($owner)->post(route('club.settings.whatsapp-messages.test', $template), ['phone' => '24123456'])->assertSessionHasErrors('phone');
        $this->actingAs($owner)->post(route('club.settings.whatsapp-messages.test', $template), ['phone' => 'abc'])->assertSessionHasErrors('phone');

        $this->asTenant($club, fn () => $template->forceFill(['status' => 'pending'])->save());
        $this->actingAs($owner)->post(route('club.settings.whatsapp-messages.test', $template), ['phone' => '91234567'])->assertSessionHasErrors('phone');
        $this->assertSame(0, $this->asTenant($club, fn () => Message::count()));
        $this->assertDatabaseMissing('audit_logs', ['event' => 'whatsapp.template_test_sent']);
    }

    public function test_the_trial_sends_are_limited_and_a_status_of_another_message_is_not_read(): void
    {
        $club = $this->club();
        $this->connect($club);
        $owner = $this->owner($club);
        $template = $this->template($club, 'class_reminder');

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($owner)->post(route('club.settings.whatsapp-messages.test', $template), ['phone' => '91234567'])->assertSessionHasNoErrors();
        }
        $this->actingAs($owner)->post(route('club.settings.whatsapp-messages.test', $template), ['phone' => '91234567'])->assertSessionHasErrors('phone');
        $this->assertSame(10, $this->asTenant($club, fn () => Message::count()));

        // A message that is not a trial (a member's) is not read from here.
        $member = $this->member($club);
        $welcome = $this->asTenant($club, fn () => Message::where('member_id', $member->id)->firstOrFail());
        $this->actingAs($owner)->getJson(route('club.settings.whatsapp-messages.test-status', $welcome->id))->assertNotFound();
    }

    public function test_the_invoice_pdf_message_carries_a_sample_pdf(): void
    {
        $club = $this->club();
        $this->connect($club);
        $template = $this->template($club, 'invoice_paid');

        $this->actingAs($this->owner($club))->post(route('club.settings.whatsapp-messages.test', $template), ['phone' => '91234567'])->assertSessionHasNoErrors();

        $this->asTenant($club, function () {
            $message = Message::where('template_key', 'invoice_paid')->sole();
            $this->assertSame(Message::SENT, $message->status, 'its header is the sample PDF');
            $attachment = $message->attachments()->sole();
            $this->assertSame('application/pdf', $attachment->mime);
            $this->assertNotNull($attachment->provider_media_id);
        });
    }

    public function test_the_page_offers_a_trial_only_for_an_approved_message(): void
    {
        $club = $this->club();
        $this->connect($club);
        $this->asTenant($club, fn () => MessageTemplate::where('key', 'order_ready')->update(['status' => 'draft']));

        $this->actingAs($this->owner($club))->get(route('club.settings.whatsapp-messages'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Club/Settings/WhatsAppMessages')
                ->where('messages', fn ($messages) => collect($messages)->firstWhere('key', 'order_ready')['can_try'] === false
                    && collect($messages)->firstWhere('key', 'membership_expiring')['can_try'] === true
                    && collect($messages)->firstWhere('key', 'pt_session_booked')['group'] === 'pt'));
    }
}
