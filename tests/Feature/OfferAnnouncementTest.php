<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\TemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A new offer announced on WhatsApp on its first day (owner's request, 2026-12-24): only once the owner switches it on
 * and Meta approved its text, only to members who agreed to marketing messages, once each per offer period.
 */
class OfferAnnouncementTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->setTime(12, 0));
    }

    private function connected(bool $on = true): Tenant
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            TemplateCatalog::seedDefaults();
            MessageTemplate::query()->update(['status' => 'approved']);
            TenantIntegration::create(['provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-OFFER',
                'credentials' => ['phone_number_id' => 'PNID-OFFER', 'access_token' => 'x'], 'settings' => ['vendor' => 'meta']]);
        });
        if ($on) {
            $this->switchOn($club);
        }

        return $club->fresh();
    }

    private function switchOn(Tenant $club): void
    {
        $this->actingAs($this->owner($club))->put(route('club.automation.update'), ['on' => ['offer_started' => true], 'hour' => 10])->assertSessionHasNoErrors();
        auth()->logout();
    }

    private function offer(Tenant $club, int $from, int $to, array $extra = []): MembershipPlan
    {
        return $this->plan($club, $extra + ['name' => 'الماسية', 'price' => 45, 'category' => 'offer',
            'offer_starts_on' => today()->addDays($from)->toDateString(), 'offer_ends_on' => today()->addDays($to)->toDateString()]);
    }

    private function remind(Tenant $club): void
    {
        $this->artisan('gym:send-reminders', ['--tenant' => $club->slug])->assertSuccessful();
    }

    /** @return list<int> the members who were sent it, one entry a message (skipped ones included). */
    private function recipients(Tenant $club): array
    {
        return $this->asTenant($club, fn () => Message::where('template_key', 'offer_started')->orderBy('member_id')->pluck('member_id')->all());
    }

    public function test_it_goes_on_the_first_day_once_and_only_to_who_agreed(): void
    {
        $club = $this->connected();
        $agreed = $this->member($club, ['full_name' => 'نورة سالم', 'marketing_opt_in' => true]);
        $this->member($club, ['marketing_opt_in' => false]);
        $left = $this->member($club, ['marketing_opt_in' => true]);
        $this->asTenant($club, fn () => $left->forceFill(['marketing_opt_out_at' => now()])->save());
        $offer = $this->offer($club, 2, 9);

        $this->remind($club);
        $this->assertSame([], $this->recipients($club), 'not before its first day');

        $this->travel(2)->days();
        $this->remind($club);
        $this->remind($club);
        $this->travel(1)->days();
        $this->remind($club);
        $this->assertSame([$agreed->id], $this->recipients($club));

        $this->asTenant($club, function () use ($offer) {
            $body = Message::where('template_key', 'offer_started')->sole()->body;
            foreach (['نورة', 'الماسية', '45.000', $offer->offer_starts_on->format('Y-m-d'), $offer->offer_ends_on->format('Y-m-d'), 'plan='.$offer->id] as $part) {
                $this->assertStringContainsString($part, $body);
            }
            $this->assertNotNull($offer->fresh()->offer_announced_at);
        });
    }

    public function test_nothing_goes_while_it_is_off_and_the_switch_sends_no_offer_already_running(): void
    {
        $club = $this->connected(on: false);
        $this->member($club, ['marketing_opt_in' => true]);
        $this->offer($club, 0, 9);
        $this->remind($club);
        $this->assertSame([], $this->recipients($club));

        $this->travel(1)->days();
        $this->switchOn($club);
        $this->remind($club);
        $this->assertSame([], $this->recipients($club), 'it began before the switch');
    }

    public function test_ordinary_hidden_and_undated_plans_are_not_announced(): void
    {
        $club = $this->connected();
        $this->member($club, ['marketing_opt_in' => true]);
        $this->offer($club, 0, 9, ['category' => 'regular']);
        $this->offer($club, 0, 9, ['is_public' => false]);
        $this->offer($club, 0, 9, ['is_active' => false]);
        $this->plan($club, ['category' => 'offer']);

        $this->remind($club);
        $this->assertSame([], $this->recipients($club));
    }

    public function test_it_waits_for_meta_to_approve_the_text(): void
    {
        $club = $this->connected();
        $member = $this->member($club, ['marketing_opt_in' => true]);
        $offer = $this->offer($club, 0, 9);
        $status = fn (string $to) => $this->asTenant($club, fn () => MessageTemplate::where('key', 'offer_started')->update(['status' => $to]));

        $status('draft');
        $this->remind($club);
        $this->assertSame([], $this->recipients($club), 'no skipped message written either');
        $this->asTenant($club, fn () => $this->assertNull($offer->fresh()->offer_announced_at));

        $status('approved');
        $this->travel(1)->days();
        $this->remind($club);
        $this->assertSame([$member->id], $this->recipients($club));
    }

    public function test_a_new_first_day_announces_it_again_and_another_edit_does_not(): void
    {
        $club = $this->connected();
        $member = $this->member($club, ['marketing_opt_in' => true]);
        $offer = $this->offer($club, 0, 3);
        $this->remind($club);
        $owner = $this->owner($club);
        $save = function (string $from, string $to, string $price) use ($owner, $offer) {
            $this->actingAs($owner)->put(route('club.plans.update', $offer), ['name' => 'الماسية', 'allows_gym' => true, 'allows_classes' => false,
                'duration_value' => 1, 'duration_unit' => 'month', 'price' => $price, 'is_active' => true, 'is_public' => true,
                'category' => 'offer', 'offer_starts_on' => $from, 'offer_ends_on' => $to])->assertSessionHasNoErrors();
            auth()->logout();
        };

        $save(today()->toDateString(), today()->addDays(5)->toDateString(), '40');
        $this->remind($club);
        $this->assertSame([$member->id], $this->recipients($club), 'a price or a last day changed: not a new offer');

        $save(today()->addDays(10)->toDateString(), today()->addDays(20)->toDateString(), '40');
        $this->travel(10)->days();
        $this->remind($club);
        $this->assertSame([$member->id, $member->id], $this->recipients($club));
    }
}
