<?php

namespace App\Modules\Website\Content;

use App\Core\Support\SiteLanguage;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Website\Support\GiftLinks;

/**
 * The club's price list as the website shows it (owner's request, 2026-12-02), read live from the gym system on every
 * request, in the page's language. Four groups, in this order, each only when it has something public and on sale:
 *
 *  - «اشتراكات اللياقة والأجهزة»: membership plans of category «regular»;
 *  - «عروض الافتتاح»: plans of category «offer», inside their offer window (with its last day when set);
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
     * @return list<array{key: string, kind: string, title: string, items: list<array<string, mixed>>}>
     */
    public function groups(?int $limit = null, bool $programs = false): array
    {
        $giftsOnline = $this->gifts->siteSells();
        $plans = MembershipPlan::public()->when($programs, fn ($q) => $q->with('programs:id,name,name_en'))
            ->orderByDesc('is_featured')->orderBy('sort')->orderBy('id')->get()
            ->groupBy(fn (MembershipPlan $p) => isset(MembershipPlan::CATEGORIES[$p->category]) ? $p->category : 'regular');
        $packages = PtPackage::where('is_active', true)->where('is_public', true)->orderBy('sort')->orderBy('price')->orderBy('id')->get()
            ->groupBy(fn (PtPackage $p) => $p->service === 'nutrition' ? 'nutrition' : 'training');

        $groups = [];
        foreach (MembershipPlan::CATEGORIES as $key => $title) {
            $items = ($plans[$key] ?? collect())->when($limit, fn ($c) => $c->take($limit))
                ->map(fn (MembershipPlan $p) => $this->plan($p, $giftsOnline, $programs))->values()->all();
            if ($items !== []) {
                $groups[] = ['key' => $key, 'kind' => 'plans', 'title' => SiteLanguage::word($title), 'items' => $items];
            }
        }
        foreach (self::PACKAGE_GROUPS as $key => $title) {
            $items = ($packages[$key] ?? collect())->when($limit, fn ($c) => $c->take($limit))
                ->map(fn (PtPackage $p) => $this->package($p))->values()->all();
            if ($items !== []) {
                $groups[] = ['key' => $key, 'kind' => 'packages', 'title' => SiteLanguage::word($title), 'items' => $items];
            }
        }

        return $groups;
    }

    /** @return array<string, mixed> */
    public function plan(MembershipPlan $p, ?bool $giftsOnline = null, bool $programs = false): array
    {
        return GymPresenter::sitePlan($p, $giftsOnline) + [
            'join_url' => route('site.join', ['plan' => $p->id]),
            // The last day of an offer, when it has one (the card says until when).
            'offer_ends_on' => $p->offer_ends_on?->toDateString(),
            // A plan without classes lists no programs, even one linked before its classes were taken off.
            'programs' => $programs && $p->allowsClasses() ? $p->programs->map(fn ($g) => SiteLanguage::pick($g->name, $g->name_en))->values()->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    public function package(PtPackage $p): array
    {
        return [
            'id' => $p->id,
            'service' => $p->service === 'nutrition' ? 'nutrition' : 'training',
            'name' => SiteLanguage::pick($p->name, $p->name_en),
            'description' => SiteLanguage::pick($p->description, $p->description_en),
            'features' => SiteLanguage::pickList($p->features, $p->features_en) ?? [],
            'price' => (string) $p->price,
            'sessions_count' => (int) $p->sessions_count,
            'session_minutes' => (int) $p->session_minutes,
            'validity_days' => $p->validity_days,
            'validity_months' => $p->validity_months,
            // Its length in the page's language («3 أشهر», "60 days"); null when it does not expire.
            'duration_label' => self::packageDuration($p),
            'whatsapp_group' => (bool) $p->whatsapp_group,
            // A gift of a package is not sold yet: GiftLinks::buyPackage() is where its link will come from.
            'gift_url' => $this->gifts->buyPackage($p),
        ];
    }

    /** A package's length in the page's language, or null when it does not expire. */
    public static function packageDuration(PtPackage $p): ?string
    {
        $english = SiteLanguage::isEnglish();
        if ($p->validity_months) {
            $n = (int) $p->validity_months;
            if ($english) {
                return $n.' month'.($n === 1 ? '' : 's');
            }

            return match (true) {
                $n === 1 => 'شهر',
                $n === 2 => 'شهران',
                $n <= 10 => $n.' أشهر',
                default => $n.' شهرًا',
            };
        }
        if ($p->validity_days) {
            $n = (int) $p->validity_days;
            if ($english) {
                return $n.' day'.($n === 1 ? '' : 's');
            }

            return match (true) {
                $n === 1 => 'يوم',
                $n === 2 => 'يومان',
                $n <= 10 => $n.' أيام',
                default => $n.' يومًا',
            };
        }

        return null;
    }
}
