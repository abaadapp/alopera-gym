<?php

namespace Tests\Feature;

use App\Core\Notifications\StaffNotifier;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\TemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The owner's own WhatsApp (owner's decision, 2026-12-01): her number and the kinds she wants, set on the automatic
 * messages page; a subscription, a payment and the bell's notifications reach it once each, only the kinds left on.
 */
class OwnerAlertsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function alertsClub(): Tenant
    {
        Http::fake(['*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]], 200)]);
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

    private function owners(Tenant $club): array
    {
        return $this->asTenant($club, fn () => Message::where('template_key', 'owner_alert')->orderBy('id')->get()
            ->map(fn (Message $m) => [$m->to_phone, $m->template_params[0]])->all());
    }

    public function test_her_number_and_kinds_are_saved_and_a_sale_and_its_payment_reach_her_once(): void
    {
        $club = $this->alertsClub();
        $this->fundAccounts($club);
        $owner = $this->owner($club);
        $this->actingAs($owner)->put(route('club.automation.update'), ['hour' => 10, 'owner_alerts' => [
            'enabled' => true, 'phone' => '9123 4567', 'categories' => ['subscriptions' => true, 'sales' => true, 'finance' => false, 'reminders' => true, 'system' => true],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($owner)->get(route('club.automation.index'))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('ownerAlerts.enabled', true)->where('ownerAlerts.phone', '96891234567')->where('ownerAlerts.categories.finance', false));

        $member = $this->member($club, ['full_name' => 'سارة الهنائية']);
        $plan = $this->plan($club, ['name' => 'الشهرية', 'price' => 25]);
        $this->asTenant($club, function () use ($member, $plan) {
            $invoice = app(MembershipService::class)->sell($member, $plan, ['invoice_message' => false])->invoice()->first();
            app(PaymentService::class)->record($invoice, $invoice->balance(), 'cash');
        });

        $this->assertEqualsCanonicalizing([['96891234567', 'دفعة مستلمة'], ['96891234567', 'اشتراك جديد']], $this->owners($club));
        $this->asTenant($club, fn () => $this->assertSame(0, Message::where('template_key', 'owner_alert')->where('status', Message::SKIPPED)->count()));

        // The bell's notifications go on by kind: a ledger one (finance, off) does not, a document one does — once.
        $this->asTenant($club, function () {
            app(StaffNotifier::class)->notify('accounting.view', 'ledger:x:1', 'ledger', 'قيد لم يُرحّل');
            app(StaffNotifier::class)->notify('documents.view', 'document-alert:7', 'document', 'السجل التجاري ينتهي بعد 7 أيام');
            app(StaffNotifier::class)->notify('documents.view', 'document-alert:7', 'document', 'السجل التجاري ينتهي بعد 7 أيام');
        });
        $titles = array_column($this->owners($club), 1);
        $this->assertSame(1, count(array_keys($titles, 'مستند')));
        $this->assertNotContains('الحسابات', $titles);
    }

    public function test_nothing_goes_while_switched_off_and_a_number_is_needed_to_switch_on(): void
    {
        $club = $this->alertsClub();
        $this->actingAs($this->owner($club))->put(route('club.automation.update'), ['hour' => 10, 'owner_alerts' => ['enabled' => true, 'phone' => '']])->assertSessionHasErrors('owner_alerts.phone');
        $this->asTenant($club, fn () => app(StaffNotifier::class)->notify('documents.view', 'document-alert:1', 'document', 'مستند'));
        $this->assertSame([], $this->owners($club));
    }
}
