<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Messaging\Models\Campaign;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\CampaignService;
use App\Modules\Messaging\Services\TemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A WhatsApp campaign goes out only when it can (QA WEB-03, WEB-04, WEB-11):
 * - not while the WhatsApp connection lacks its keys: launching says why instead of «بدأ إرسال الحملة», and the
 *   connection is not switched on without them;
 * - only with a marketing template: a service message (an invoice, a welcome) or the staff's own alert is never sent
 *   to an audience, neither offered in the list nor accepted from a hand-made request;
 * - the list of templates says what each one is for (the event's Arabic name), each once.
 */
class CampaignGuardsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function whatsapp(Tenant $club, array $credentials, bool $enabled = true): void
    {
        $this->asTenant($club, function () use ($credentials, $enabled) {
            TenantIntegration::create(['provider' => 'whatsapp', 'is_enabled' => $enabled, 'credentials' => $credentials, 'public_identifier' => $credentials['phone_number_id'] ?? null]);
            TemplateCatalog::seedDefaults(approved: true);
            MessageTemplate::query()->update(['status' => 'approved']);
        });
    }

    private function offer(Tenant $club): MessageTemplate
    {
        return $this->asTenant($club, fn () => MessageTemplate::create(['key' => 'custom_offer', 'name' => 'offer_december', 'category' => 'marketing', 'body' => 'عرض {{1}}', 'variables' => ['member_name'], 'status' => 'approved']));
    }

    public function test_a_campaign_does_not_start_while_whatsapp_lacks_its_keys(): void
    {
        Queue::fake();
        $club = $this->club();
        // Switched on, as an older save allowed, with neither the Phone number ID nor the Access token.
        $this->whatsapp($club, []);
        $this->member($club, ['marketing_opt_in' => true]);
        $template = $this->offer($club);
        $campaign = $this->asTenant($club, fn () => Campaign::create(['name' => 'Offer', 'message_template_id' => $template->id, 'audience' => ['segment' => 'all']]));

        $this->actingAs($this->owner($club))->from(route('club.campaigns.show', $campaign))->post(route('club.campaigns.launch', $campaign))
            ->assertRedirect()->assertSessionMissing('success')->assertSessionHasErrors(['error' => CampaignService::NOT_READY]);
        $this->assertSame(Campaign::DRAFT, $this->asTenant($club, fn () => $campaign->fresh()->status), 'the campaign «started» with no way to send');
        $this->assertSame(0, $this->asTenant($club, fn () => Message::where('campaign_id', $campaign->id)->count()));
    }

    public function test_a_campaign_starts_once_the_keys_are_there(): void
    {
        Queue::fake();
        $club = $this->club();
        $this->whatsapp($club, ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test']);
        $template = $this->offer($club);
        $campaign = $this->asTenant($club, fn () => Campaign::create(['name' => 'Offer', 'message_template_id' => $template->id, 'audience' => ['segment' => 'all']]));

        $this->actingAs($this->owner($club))->post(route('club.campaigns.launch', $campaign))->assertSessionHas('success', 'بدأ إرسال الحملة.');
        $this->assertSame(Campaign::SENDING, $this->asTenant($club, fn () => $campaign->fresh()->status));
    }

    public function test_whatsapp_is_not_switched_on_without_its_keys(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $this->actingAs($owner)->put(route('club.integrations.update', 'whatsapp'), ['is_enabled' => true, 'mode' => 'live', 'credentials' => ['phone_number_id' => 'PNID-1']])
            ->assertSessionHasErrors('is_enabled');
        $this->assertFalse((bool) $this->asTenant($club, fn () => TenantIntegration::where('provider', 'whatsapp')->value('is_enabled')));

        // Saved switched off, the keys typed so far are kept; switched on once the token is there too.
        $this->actingAs($owner)->put(route('club.integrations.update', 'whatsapp'), ['is_enabled' => false, 'mode' => 'live', 'credentials' => ['phone_number_id' => 'PNID-1']])
            ->assertSessionHasNoErrors();
        $this->actingAs($owner)->put(route('club.integrations.update', 'whatsapp'), ['is_enabled' => true, 'mode' => 'live', 'credentials' => ['access_token' => 'EAAG-test']])
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) $this->asTenant($club, fn () => TenantIntegration::where('provider', 'whatsapp')->value('is_enabled')));

        // 360dialog needs its API key instead of Meta's token.
        $other = $this->club('Other');
        $this->actingAs($this->owner($other))->put(route('club.integrations.update', 'whatsapp'), ['is_enabled' => true, 'mode' => 'live', 'vendor' => '360dialog', 'credentials' => ['phone_number_id' => 'PNID-2']])
            ->assertSessionHasErrors('is_enabled');
        $this->actingAs($this->owner($other))->put(route('club.integrations.update', 'whatsapp'), ['is_enabled' => true, 'mode' => 'live', 'vendor' => '360dialog', 'credentials' => ['phone_number_id' => 'PNID-2', 'api_key' => 'd360-key']])
            ->assertSessionHasNoErrors();
    }

    public function test_only_marketing_templates_are_offered_and_accepted(): void
    {
        $club = $this->club();
        $this->whatsapp($club, ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test']);
        $offer = $this->offer($club);
        [$ownerAlert, $welcome] = $this->asTenant($club, fn () => [MessageTemplate::where('key', 'owner_alert')->firstOrFail(), MessageTemplate::where('key', 'member_welcome')->firstOrFail()]);
        $owner = $this->owner($club);

        $this->actingAs($owner)->get(route('club.campaigns.index'))->assertOk()
            ->assertInertia(function (Assert $page) use ($offer) {
                $templates = collect($page->toArray()['props']['templates']);
                $this->assertContains($offer->id, $templates->pluck('id'));
                $this->assertSame(['marketing'], $templates->pluck('category')->unique()->values()->all(), 'a service or staff template is offered for a campaign');
            });

        foreach ([$ownerAlert, $welcome] as $template) {
            $this->actingAs($owner)->post(route('club.campaigns.store'), ['name' => 'X', 'message_template_id' => $template->id, 'segment' => 'all'])
                ->assertSessionHasErrors('message_template_id');
        }
        $this->assertSame(0, $this->asTenant($club, fn () => Campaign::count()));

        $this->actingAs($owner)->post(route('club.campaigns.store'), ['name' => 'Offer', 'message_template_id' => $offer->id, 'segment' => 'all'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asTenant($club, fn () => Campaign::count()));
    }

    public function test_a_campaign_saved_earlier_with_a_service_template_does_not_start(): void
    {
        Queue::fake();
        $club = $this->club();
        $this->whatsapp($club, ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test']);
        $campaign = $this->asTenant($club, fn () => Campaign::create(['name' => 'Alert', 'message_template_id' => MessageTemplate::where('key', 'owner_alert')->value('id'), 'audience' => ['segment' => 'all']]));

        $this->actingAs($this->owner($club))->post(route('club.campaigns.launch', $campaign))
            ->assertSessionHasErrors(['error' => 'قالب الحملة ليس قالبًا تسويقيًا: الحملات تُرسل بقالب تسويقي فقط.']);
        $this->assertSame(Campaign::DRAFT, $this->asTenant($club, fn () => $campaign->fresh()->status));
    }

    public function test_the_template_list_says_what_each_is_for_once(): void
    {
        $club = $this->club();
        $this->whatsapp($club, ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test']);
        $this->offer($club);
        // The same Meta template in two languages: two rows, told apart.
        $this->asTenant($club, function () {
            MessageTemplate::create(['key' => 'custom_offer_en', 'name' => 'offer_december', 'language' => 'en', 'category' => 'marketing', 'body' => 'Offer {{1}}', 'variables' => ['member_name'], 'status' => 'approved']);
        });

        $this->actingAs($this->owner($club))->get(route('club.campaigns.index'))->assertOk()
            ->assertInertia(function (Assert $page) {
                $templates = collect($page->toArray()['props']['templates']);
                $followup = $templates->firstWhere('key', 'membership_followup');
                $this->assertSame(TemplateCatalog::label('membership_followup'), $followup['label'], 'the event\'s Arabic name, not alopera_membership_followup');
                $labels = $templates->pluck('label');
                $this->assertSame($labels->unique()->count(), $labels->count(), 'one entry appears twice: '.$labels->implode(' | '));
            });
    }
}
