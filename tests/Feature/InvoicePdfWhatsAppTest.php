<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\MetaTemplates;
use App\Modules\Messaging\Services\TemplateCatalog;
use App\Modules\Payments\Models\PaymentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The paid invoice sent as a PDF on WhatsApp (owner's decision, 2026-12-01): in place of the payment thanks once its
 * template is approved, again by hand from the invoice, and the template submitted to Meta with its document header.
 */
class InvoicePdfWhatsAppTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.whatsapp.driver' => 'meta']);
        Http::fake([
            '*/media' => Http::response(['id' => 'MEDIA-1'], 200),
            '*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]], 200),
            '*/app' => Http::response(['id' => 'APP-1'], 200),
            '*/APP-1/uploads*' => Http::response(['id' => 'upload:SESSION'], 200),
            '*/upload:SESSION' => Http::response(['h' => 'HANDLE-1'], 200),
            '*/message_templates*' => Http::response(['id' => 'TPL-1', 'data' => []], 200),
            '*' => Http::response([], 200),
        ]);
    }

    private function whatsappClub(): Tenant
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            TenantIntegration::create([
                'provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-1',
                'credentials' => ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test'], 'settings' => ['vendor' => 'meta', 'waba_id' => 'WABA-1'],
            ]);
            TemplateCatalog::seedDefaults();
            MessageTemplate::query()->update(['status' => MessageTemplate::APPROVED]);
        });

        return $club;
    }

    public function test_paying_an_invoice_in_full_sends_it_as_a_pdf_in_the_thanks(): void
    {
        $club = $this->whatsappClub();
        $this->fundAccounts($club);
        $member = $this->member($club, ['phone' => '96891234567', 'whatsapp_opt_in' => true]);
        $plan = $this->plan($club, ['price' => 25]);
        $this->actingAs($this->owner($club));

        $invoice = $this->asTenant($club, function () use ($member, $plan) {
            $invoice = app(MembershipService::class)->sell($member, $plan, ['invoice_message' => false])->invoice()->first();
            app(PaymentService::class)->record($invoice, $invoice->balance(), 'cash');

            return $invoice->fresh();
        });

        $message = $this->asTenant($club, fn () => Message::where('template_key', 'invoice_paid')->sole());
        $this->assertSame(Message::SENT, $message->status, (string) $message->error_message);
        $this->asTenant($club, fn () => $this->assertSame(0, Message::where('template_key', 'payment_received')->count(), 'one thanks, with the invoice'));
        Http::assertSent(function (Request $r) use ($invoice) {
            $header = collect($r['template']['components'] ?? [])->firstWhere('type', 'header');

            return ($r['type'] ?? null) === 'template' && $header
                && $header['parameters'][0]['document']['id'] === 'MEDIA-1'
                && $header['parameters'][0]['document']['filename'] === 'invoice-'.$invoice->number.'.pdf';
        });
        $this->asTenant($club, fn () => $this->assertSame('application/pdf', $message->attachments()->sole()->mime));

        // Again, by hand, from the invoice page.
        $this->post(route('club.invoices.send-pdf', $invoice))->assertSessionHas('success');
        $this->asTenant($club, fn () => $this->assertSame(2, Message::where('template_key', 'invoice_paid')->count()));
    }

    public function test_without_the_template_approved_the_usual_thanks_go_and_the_button_says_why(): void
    {
        $club = $this->whatsappClub();
        $this->asTenant($club, fn () => MessageTemplate::where('key', 'invoice_paid')->update(['status' => 'draft']));
        $member = $this->member($club, ['phone' => '96891234567', 'whatsapp_opt_in' => true]);
        $plan = $this->plan($club, ['price' => 25]);
        $this->actingAs($this->owner($club));

        $invoice = $this->asTenant($club, function () use ($member, $plan) {
            $invoice = app(MembershipService::class)->sell($member, $plan, ['invoice_message' => false])->invoice()->first();
            app(PaymentService::class)->record($invoice, $invoice->balance(), 'cash');

            return $invoice->fresh();
        });
        $this->asTenant($club, fn () => $this->assertSame([0, 1], [Message::where('template_key', 'invoice_paid')->count(), Message::where('template_key', 'payment_received')->count()]));
        $this->post(route('club.invoices.send-pdf', $invoice))->assertSessionHas('error');
    }

    public function test_the_template_goes_to_meta_with_a_document_header_and_a_sample_file(): void
    {
        $club = $this->whatsappClub();
        $this->asTenant($club, function () {
            $template = MessageTemplate::where('key', 'invoice_paid')->first();
            $template->forceFill(['status' => 'draft'])->save();
            app(MetaTemplates::class)->submit($template, $template->body);
        });

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/upload:SESSION') && $r->hasHeader('file_offset', '0'));
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), '/message_templates') || $r->method() !== 'POST') {
                return false;
            }
            $header = collect($r['components'])->firstWhere('type', 'HEADER');

            return $header && $header['format'] === 'DOCUMENT' && $header['example']['header_handle'] === ['HANDLE-1'];
        });
    }

    public function test_a_payment_link_is_sent_from_the_clubs_number_to_the_member_with_that_phone(): void
    {
        $club = $this->whatsappClub();
        $this->asTenant($club, fn () => TenantIntegration::create([
            'provider' => 'paymob', 'is_enabled' => true, 'mode' => 'test',
            'credentials' => ['secret_key' => 'sk', 'public_key' => 'pk', 'hmac_secret' => 'h', 'integration_ids' => '111'],
        ]));
        $this->member($club, ['phone' => '96891234567', 'whatsapp_opt_in' => true, 'full_name' => 'سارة الهنائية']);
        $this->actingAs($this->owner($club))->post(route('club.payment-links.store'), ['amount' => '12.340', 'description' => 'حصص خاصة', 'customer_name' => 'سارة', 'customer_phone' => '91234567', 'valid_days' => 7])->assertSessionHasNoErrors();
        $link = $this->asTenant($club, fn () => PaymentLink::sole());

        $this->post(route('club.payment-links.send', $link))->assertSessionHas('success');
        $message = $this->asTenant($club, fn () => Message::where('template_key', 'payment_link')->sole());
        $this->assertSame(['سارة', 'حصص خاصة', '12.340 OMR'], array_slice($message->template_params, 0, 3));
        $this->assertStringContainsString('/pay/', $message->template_params[3]);

        // Someone with no member file (a new subscriber, a walk-in): from the club's number too, to the invoice's phone.
        $this->post(route('club.payment-links.store'), ['amount' => '5.000', 'description' => 'منتج', 'customer_name' => 'زائرة', 'customer_phone' => '99887766', 'valid_days' => 7])->assertSessionHasNoErrors();
        $other = $this->asTenant($club, fn () => PaymentLink::latest('id')->first());
        $this->post(route('club.payment-links.send', $other))->assertSessionHas('success');
        $sent = $this->asTenant($club, fn () => Message::where('template_key', 'payment_link')->latest('id')->first());
        $this->assertSame(['96899887766', 'زائرة'], [$sent->to_phone, $sent->template_params[0]]);

        // No phone at all: said so, nothing queued.
        $this->post(route('club.payment-links.store'), ['amount' => '5.000', 'description' => 'منتج', 'customer_name' => 'بلا رقم', 'valid_days' => 7])->assertSessionHasNoErrors();
        $none = $this->asTenant($club, fn () => PaymentLink::latest('id')->first());
        $this->post(route('club.payment-links.send', $none))->assertSessionHas('error');
    }
}
