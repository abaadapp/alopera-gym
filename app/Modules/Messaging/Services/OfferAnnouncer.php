<?php

namespace App\Modules\Messaging\Services;

use App\Core\Tenancy\TenantContext;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Messaging\Models\MessageTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A new offer announced on WhatsApp (owner's request, 2026-12-24): on its first day, at the club's hour for the daily
 * messages (gym:send-reminders --due), each member who agreed to marketing messages gets the «offer_started» template —
 * the offer's name, price, first and last days, and its sign-up link. Automatic once the owner switches it on
 * (WhatsAppAutomation, off by default).
 *
 * - Once per offer period: the plan keeps when it was announced (offer_announced_at), and each member's message has its
 *   own dedupe key (the plan, its first day, the member). Changing the offer's first day opens a new period (PlanController).
 * - Only an offer with both days, public, active, on sale today, whose first day is on or after the day the switch was
 *   turned on: offers already running then (the opening offers) are never sent out by the switch.
 * - Nothing while the template is not approved by Meta: the offer is not marked, so it goes out at the next run after
 *   the approval, while the offer still runs. Members who cannot receive it are not written a skipped message each.
 */
final class OfferAnnouncer
{
    public const EVENT = 'offer_started';

    public function __construct(private readonly TenantContext $tenants, private readonly WhatsAppService $whatsapp) {}

    /** Announce the offers that start today (or started since, unannounced). Returns how many messages were queued. */
    public function announce(?CarbonImmutable $today = null): int
    {
        $tenant = $this->tenants->require();
        $since = WhatsAppAutomation::enabledSince($tenant, self::EVENT);
        if ($since === null || ! $this->whatsapp->enabled() || ! $this->templateReady()) {
            return 0;
        }
        $today ??= MembershipPlan::clubToday();
        $first = $since->setTimezone($tenant->timezone ?: config('app.timezone'))->toDateString();

        $offers = MembershipPlan::public()->where('category', 'offer')
            ->whereNotNull('offer_starts_on')->whereNotNull('offer_ends_on')
            ->whereDate('offer_starts_on', '>=', $first)->whereDate('offer_starts_on', '<=', $today->toDateString())
            ->whereNull('offer_announced_at')->orderBy('offer_starts_on')->orderBy('id')->get();

        $queued = 0;
        foreach ($offers as $offer) {
            $queued += $this->announceOne($offer);
        }

        return $queued;
    }

    /** The template there, approved by Meta, and carrying the values sent. */
    private function templateReady(): bool
    {
        $template = MessageTemplate::where('key', self::EVENT)->first();

        return $template !== null && $template->isUsable() && TemplateCatalog::isCurrent($template);
    }

    private function announceOne(MembershipPlan $offer): int
    {
        $values = [
            'club_name' => $this->tenants->require()->name,
            'plan_name' => (string) $offer->name,
            'amount' => number_format((float) $offer->price, 3).' '.$this->tenants->require()->currency,
            'starts_on' => $offer->offer_starts_on->format('Y-m-d'),
            'ends_on' => $offer->offer_ends_on->format('Y-m-d'),
            'offer_link' => route('site.join', ['club' => $this->tenants->require()->slug, 'plan' => $offer->id]),
        ];
        $queued = 0;
        Member::query()->where('marketing_opt_in', true)->whereNull('marketing_opt_out_at')->where('whatsapp_opt_in', true)
            ->where('status', '!=', Member::BLOCKED)->orderBy('id')
            ->chunkById(200, function ($members) use ($offer, $values, &$queued) {
                foreach ($members as $member) {
                    $message = DB::transaction(fn () => $this->whatsapp->queueTemplate($member, self::EVENT, $values + [
                        'member_name' => explode(' ', trim($member->full_name))[0] ?: $member->full_name,
                    ], $offer, 'offer:'.$offer->id.':'.$offer->offer_starts_on->toDateString().':'.$member->id));
                    $queued += $message && $message->status !== 'skipped' ? 1 : 0;
                }
            });

        // Marked last: a run cut half-way goes on at the next one, and the dedupe keys keep whoever has it from a second.
        MembershipPlan::whereKey($offer->id)->update(['offer_announced_at' => now()]);

        return $queued;
    }
}
