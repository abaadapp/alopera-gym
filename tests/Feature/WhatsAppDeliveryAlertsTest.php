<?php

namespace Tests\Feature;

use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\MetaTemplates;
use App\Modules\Messaging\Services\TemplateCatalog;
use App\Modules\Payments\Models\PaymentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A WhatsApp message that does not reach its member is never lost silently: the club is told why, on the member (or
 * the invoice) to put right; a message Meta refuses is told too. Every default text is one Meta accepts.
 */
class WhatsAppDeliveryAlertsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.app_secret' => 'app-secret', 'services.whatsapp.verify_token' => 'verify-me']);
    }

    private function enableWhatsApp(Tenant $club): void
    {
        $this->asTenant($club, function () {
            TenantIntegration::create([
                'provider' => 'whatsapp', 'is_enabled' => true,
                'credentials' => ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test'],
                'public_identifier' => 'PNID-1',
            ]);
            TemplateCatalog::seedDefaults();
            MessageTemplate::query()->update(['status' => 'approved']);
        });
    }

    private function deliveryStatus(string $id, string $state, array $extra = []): void
    {
        $payload = ['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => 'PNID-1'], 'statuses' => [['id' => $id, 'status' => $state] + $extra]]]]]]];
        $body = json_encode($payload);
        $this->call('POST', route('webhooks.whatsapp'), [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'), 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
    }

    public function test_a_message_whatsapp_could_not_deliver_tells_the_club_why_once(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->enableWhatsApp($club);
        $member = $this->member($club);
        $message = $this->asTenant($club, fn () => Message::where('member_id', $member->id)->where('template_key', 'member_welcome')->firstOrFail());
        $this->asTenant($club, fn () => $message->forceFill(['provider_message_id' => 'wamid.OUT9', 'status' => Message::SENT])->save());

        $failure = ['errors' => [['code' => 131026, 'title' => 'Message Undeliverable.']]];
        $this->deliveryStatus('wamid.OUT9', 'failed', $failure);
        $this->deliveryStatus('wamid.OUT9', 'failed', $failure); // the same news again: one alert

        $this->asTenant($club, function () use ($message, $owner, $member) {
            $this->assertSame(Message::FAILED, $message->fresh()->status);
            $alert = StaffNotification::where('user_id', $owner->id)->where('key', 'wa-failed:'.$message->id)->sole();
            $this->assertStringContainsString($member->full_name, $alert->text);
            $this->assertStringContainsString('غير مسجّل في واتساب', $alert->text);
        });
    }

    public function test_a_payment_link_reaches_a_customer_without_a_member_file_by_the_invoices_number(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->enableWhatsApp($club);
        $this->actingAs($owner);
        $link = $this->asTenant($club, function () {
            $invoice = app(InvoiceService::class)->issue(null, [['description' => 'اشتراك شهري', 'unit_price' => 25]], ['type' => 'other', 'customer_phone' => '91234567'], 'سالم علي');

            return PaymentLink::create(['invoice_id' => $invoice->id, 'description' => 'اشتراك شهري', 'expires_at' => now()->addDays(3)]);
        });

        $this->post(route('club.payment-links.send', $link))->assertSessionHas('success');
        $this->asTenant($club, function () {
            $message = Message::where('template_key', 'payment_link')->sole();
            $this->assertSame('96891234567', $message->to_phone);
            $this->assertNotSame(Message::SKIPPED, $message->status);
            $this->assertStringContainsString('سالم', (string) $message->body);
        });
    }

    public function test_meta_refusing_a_message_tells_whoever_manages_them(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->enableWhatsApp($club);
        $this->asTenant($club, function () use ($owner) {
            $template = MessageTemplate::where('key', 'payment_link')->sole();
            $template->forceFill(['status' => 'pending', 'meta_id' => '777'])->save();
            app(MetaTemplates::class)->applyUpdate(['message_template_id' => '777', 'event' => 'REJECTED', 'reason' => 'INVALID_FORMAT']);

            $this->assertSame('rejected', $template->fresh()->status);
            $alert = StaffNotification::where('user_id', $owner->id)->where('key', 'like', 'wa-template:'.$template->id.':rejected:%')->sole();
            $this->assertStringContainsString('إرسال رابط دفع', $alert->text);
        });
    }

    public function test_the_default_texts_of_messages_waiting_for_approval_are_ones_meta_accepts(): void
    {
        foreach (['member_welcome', 'invoice_due_soon', 'membership_expired', 'membership_expires_today', 'membership_followup', 'membership_resumed', 'owner_alert', 'payment_failed'] as $key) {
            $event = TemplateCatalog::EVENTS[$key];
            $template = new MessageTemplate(['key' => $key, 'variables' => $event['variables']]);
            MetaTemplates::check($template, $event['body']); // throws with what Meta would refuse
        }
        $this->assertTrue(true);
    }
}
