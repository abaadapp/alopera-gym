<?php

namespace App\Modules\Website\Content;

use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\TenantContext;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Website\Support\GiftLinks;
use Illuminate\Support\Collection;

/**
 * The club's price list as the website shows it (owner's request, 2026-12-02), read live from the gym system on every
 * request, in the page's language. Four groups, in this order, each only when it has something public and on sale:
 *
 *  - «اشتراكات اللياقة والأجهزة»: membership plans of category «regular»;
 *  - «العروض»: plans of category «offer», inside their offer window (with its first and last days when set);
 *  - «التدريب الشخصي»: training packages, public and active;
 *  - «باقات المتابعة الغذائية»: nutrition packages, with what they include, their length, their follow-up sessions,
 *    and the WhatsApp group note when the owner turned it on.
 *
 * A plan category added to MembershipPlan::CATEGORIES is one more group, after the others. Prices are sent as the
 * stored decimal strings; the page formats them (3 decimals for OMR). Nothing private is read: no member, no staff
 * contact.
 */
final class SiteCatalogue
{
    /** The packages' groups and their headings. */
    public const PACKAGE_GROUPS = ['training' => 'التدريب الشخصي', 'nutrition' => 'باقات المتابعة الغذائية'];

    public function __construct(private readonly GiftLinks $gifts) {}

    /**
     * @param  int|null  $limit  at most this many items in each group (the home section's «أقصى عدد»): a group is never left out for it
     * @param  bool  $programs  the programs a plan books (the plans page lists them)
     * @return list<array{key: string, kind: string, title: string, total: int, items: list<array<string, mixed>>}>
     */
    public function groups(?int $limit = null, bool $programs = false): array
    {
        $giftsOnline = $this->gifts->siteSells();

        return array_map(fn (array $group) => [
            'key' => $group['key'],
            'kind' => $group['kind'],
            'title' => SiteLanguage::word($group['title']),
            // Everything the group sells, also what «أقصى عدد» left off the home section: the section then links to the
            // rest on /plans, so no published plan is out of reach (a plan sorted fourth was missing from the home page).
            'total' => $group['items']->count(),
            'items' => $group['items']->when($limit, fn ($c) => $c->take($limit))
                ->map(fn ($item) => $group['kind'] === 'plans' ? $this->plan($item, $giftsOnline, $programs) : $this->package($item))->values()->all(),
        ], self::sellable($programs));
    }

    /**
     * The same groups, in the same order, as the records themselves (no links, not in a page's language): what the
     * website lists and what the WhatsApp assistant sells (WhatsAppAssistant). Only groups with something in them; the
     * title is the Arabic heading (SiteLanguage::word() gives it in the current language).
     *
     * @return list<array{key: string, kind: string, title: string, items: Collection<int, MembershipPlan>|Collection<int, PtPackage>}>
     */
    public static function sellable(bool $programs = false): array
    {
        $plans = MembershipPlan::public()->when($programs, fn ($q) => $q->with('programs:id,name,name_en'))
            ->orderByDesc('is_featured')->orderBy('sort')->orderBy('id')->get()
            ->groupBy(fn (MembershipPlan $p) => isset(MembershipPlan::CATEGORIES[$p->category]) ? $p->category : 'regular');
        $packages = PtPackage::where('is_active', true)->where('is_public', true)->orderBy('sort')->orderBy('price')->orderBy('id')->get()
            ->groupBy(fn (PtPackage $p) => self::packageGroup($p));

        $groups = [];
        foreach (MembershipPlan::CATEGORIES as $key => $title) {
            if (($items = $plans[$key] ?? collect())->isNotEmpty()) {
                $groups[] = ['key' => $key, 'kind' => 'plans', 'title' => $title, 'items' => $items->values()];
            }
        }
        foreach (self::PACKAGE_GROUPS as $key => $title) {
            if (($items = $packages[$key] ?? collect())->isNotEmpty()) {
                $groups[] = ['key' => $key, 'kind' => 'packages', 'title' => $title, 'items' => $items->values()];
            }
        }

        return $groups;
    }

    /** The group a package is listed in: nutrition, else training. */
    public static function packageGroup(PtPackage $p): string
    {
        return $p->serviceKind();
    }

    /** @return array<string, mixed> */
    public function plan(MembershipPlan $p, ?bool $giftsOnline = null, bool $programs = false): array
    {
        return GymPresenter::sitePlan($p, $giftsOnline) + [
            'join_url' => route('site.join', ['plan' => $p->id]),
            // An offer's first and last days, when set (the card says from when until when).
            'offer_starts_on' => $p->offer_starts_on?->toDateString(),
            'offer_ends_on' => $p->offer_ends_on?->toDateString(),
            // A plan without classes lists no programs, even one linked before its classes were taken off.
            'programs' => $programs && $p->allowsClasses() ? $p->programs->map(fn ($g) => SiteLanguage::pick($g->name, $g->name_en, $g->name_ur))->values()->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    public function package(PtPackage $p): array
    {
        return [
            'id' => $p->id,
            'service' => self::packageGroup($p),
            'name' => SiteLanguage::pick($p->name, $p->name_en, $p->name_ur),
            'description' => SiteLanguage::pick($p->description, $p->description_en, $p->description_ur),
            'features' => SiteLanguage::pickList($p->features, $p->features_en, $p->features_ur) ?? [],
            'price' => (string) $p->price,
            'sessions_count' => (int) $p->sessions_count,
            'session_minutes' => (int) $p->session_minutes,
            'validity_days' => $p->validity_days,
            'validity_months' => $p->validity_months,
            // Its length in the page's language («3 أشهر», "60 days"); null when it does not expire.
            'duration_label' => self::packageDuration($p),
            'whatsapp_group' => (bool) $p->whatsapp_group,
            // «إهداء الباقة» on a package the club offers as a gift (package gifts).
            'gift_url' => $this->gifts->buyPackage($p),
            // A training or nutrition package is bought from the sign-up page with no gym membership (owner's decisions,
            // 2026-12-15 and 2026-12-16), while the club takes sign-ups.
            'join_url' => app(TenantContext::class)->require()->setting('member_signup_enabled', true)
                ? route('site.join', ['package' => $p->id]) : null,
        ];
    }

    /** A package's length in the page's language, or null when it does not expire. */
    public static function packageDuration(PtPackage $p): ?string
    {
        if ($p->validity_months) {
            $n = (int) $p->validity_months;

            return SiteLanguage::count($n, 'month', match (true) {
                $n === 1 => 'شهر',
                $n === 2 => 'شهران',
                $n <= 10 => $n.' أشهر',
                default => $n.' شهرًا',
            });
        }
        if ($p->validity_days) {
            $n = (int) $p->validity_days;

            return SiteLanguage::count($n, 'day', match (true) {
                $n === 1 => 'يوم',
                $n === 2 => 'يومان',
                $n <= 10 => $n.' أيام',
                default => $n.' يومًا',
            });
        }

        return null;
    }
}
