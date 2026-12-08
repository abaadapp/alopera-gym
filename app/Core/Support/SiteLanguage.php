<?php

namespace App\Core\Support;

use App\Core\Tenancy\TenantContext;

/**
 * The languages of the club's website and member portal: Arabic, the default, at the plain addresses (/plans),
 * right to left; English under /en (/en/plans), left to right; Urdu under /ur (/ur/plans), right to left. The
 * language is part of the address, so each page has one address per language that search engines can list (hreflang)
 * and a visitor can share.
 *
 * Only the website and the portal have these sides. The club panel, papers and messages stay as they are; a message
 * (WhatsApp, a gift's words) is in Arabic or English only, and a visitor on the Urdu site gets the English one.
 *
 * Urdu falls back to English, then Arabic: a club's text not written in Urdu shows its English, and a fixed phrase
 * without Urdu yet (lang/ur.json, resources/js/i18n/*.ur.json) its English.
 */
final class SiteLanguage
{
    public const DEFAULT = 'ar';

    /** Every language, the default first. */
    public const ALL = ['ar', 'en', 'ur'];

    /** The languages written right to left. */
    private const RTL = ['ar', 'ur'];

    public static function current(): string
    {
        $locale = app()->getLocale();

        return in_array($locale, self::ALL, true) ? $locale : self::DEFAULT;
    }

    public static function isEnglish(): bool
    {
        return self::current() === 'en';
    }

    public static function isUrdu(): bool
    {
        return self::current() === 'ur';
    }

    /** Not the default language: links carry the language in the address (/en/plans, /ur/plans). */
    public static function isPrefixed(): bool
    {
        return self::current() !== self::DEFAULT;
    }

    public static function dir(string $locale): string
    {
        return in_array($locale, self::RTL, true) ? 'rtl' : 'ltr';
    }

    /** The language of a message sent from the page (WhatsApp, a gift's words): Arabic or English only. */
    public static function messageLanguage(): string
    {
        return self::current() === self::DEFAULT ? 'ar' : 'en';
    }

    /**
     * The language a site path is in, and the path without it: /c/club/en/plans → ['en', '/c/club/plans']. Anything
     * else is Arabic and stays as it is.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $path): array
    {
        if (preg_match('#^/c/([a-z0-9-]+)/(en|ur)(/.*)?$#', $path, $m)) {
            return [$m[2], '/c/'.$m[1].(($m[3] ?? '') === '/' ? '' : ($m[3] ?? ''))];
        }

        return [self::DEFAULT, $path];
    }

    /**
     * A site path in a language: /c/club/plans → /c/club/en/plans; on the club's own domain /plans → /en/plans and
     * / → /en. Arabic paths have no prefix.
     */
    public static function path(string $path, string $locale): string
    {
        if ($locale === self::DEFAULT) {
            return $path;
        }
        if (preg_match('#^(/c/[a-z0-9-]+)(/.*)?$#', $path, $m)) {
            $rest = $m[2] ?? '';

            return $m[1].'/'.$locale.($rest === '/' ? '' : $rest);
        }

        return '/'.$locale.($path === '/' || $path === '' ? '' : $path);
    }

    /**
     * The address of the page being served in a language: on the club's domain its clean path there, otherwise the
     * address it was asked at.
     */
    public static function address(string $locale, bool $withQuery = false): string
    {
        $tenant = app(TenantContext::class)->get();
        $path = '/'.ltrim((string) parse_url(url()->current(), PHP_URL_PATH), '/');
        $query = $withQuery && request()->getQueryString() ? '?'.request()->getQueryString() : '';

        if ($tenant?->domain) {
            $clean = preg_replace('#^/c/'.preg_quote($tenant->slug, '#').'#', '', $path) ?: '/';

            return 'https://'.$tenant->domain.self::path($clean === '' ? '/' : $clean, $locale).$query;
        }

        return url(self::path($path, $locale)).$query;
    }

    /** The page in each language, for the language switch and the hreflang links. @return array<string, string> */
    public static function alternates(bool $withQuery = false): array
    {
        return collect(self::ALL)->mapWithKeys(fn (string $l) => [$l => self::address($l, $withQuery)])->all();
    }

    /** Runs $make with the page in another language (an address for the sitemap), then puts the language back. */
    public static function in(string $locale, callable $make): mixed
    {
        $was = app()->getLocale();
        app()->setLocale($locale);
        try {
            return $make();
        } finally {
            app()->setLocale($was);
        }
    }

    /**
     * The club's words in the page's language: the English when the page is in English and the club wrote them; on
     * the Urdu page the Urdu, else the English; else the Arabic.
     */
    public static function pick(?string $arabic, ?string $english, ?string $urdu = null): ?string
    {
        $filled = fn (?string $s) => $s !== null && trim($s) !== '';

        return match (self::current()) {
            'en' => $filled($english) ? $english : $arabic,
            'ur' => $filled($urdu) ? $urdu : ($filled($english) ? $english : $arabic),
            default => $arabic,
        };
    }

    /**
     * The same for a list of lines (a plan's features, a trainer's specialties).
     *
     * @param  array<int, string>|null  $arabic
     * @param  array<int, string>|null  $english
     * @param  array<int, string>|null  $urdu
     * @return array<int, string>|null
     */
    public static function pickList(?array $arabic, ?array $english, ?array $urdu = null): ?array
    {
        $lines = fn (?array $l) => array_values(array_filter($l ?? [], fn ($x) => is_string($x) && trim($x) !== ''));
        $english = $lines($english);
        $urdu = $lines($urdu);

        return match (self::current()) {
            'en' => $english !== [] ? $english : $arabic,
            'ur' => $urdu !== [] ? $urdu : ($english !== [] ? $english : $arabic),
            default => $arabic,
        };
    }

    /**
     * A fixed Arabic phrase of the site (a default heading, a label) in the page's language: lang/en.json, or
     * lang/ur.json and then lang/en.json.
     */
    public static function word(string $arabic): string
    {
        if ($arabic === '' || self::current() === self::DEFAULT) {
            return $arabic;
        }

        return self::phrase($arabic, self::current());
    }

    /**
     * A fixed phrase that has its English beside it in the code (a label with an _EN list): the English on the English
     * page, the Urdu of the Arabic (lang/ur.json) or else the English on the Urdu page, the Arabic otherwise.
     */
    public static function label(string $arabic, string $english): string
    {
        return match (self::current()) {
            'en' => $english,
            'ur' => self::has($arabic, 'ur') ? self::phrase($arabic, 'ur') : $english,
            default => $arabic,
        };
    }

    /** A length in the page's language: «3 أشهر», "3 months", «3 مہینے». The unit is hour, day, week, month or year. */
    public static function count(int $n, string $unit, string $arabic): string
    {
        return match (self::current()) {
            'en' => $n.' '.$unit.($n === 1 ? '' : 's'),
            'ur' => $n.' '.(self::URDU_UNITS[$unit][$n === 1 ? 0 : 1] ?? $unit),
            default => $arabic,
        };
    }

    /** Urdu units, one and many. */
    private const URDU_UNITS = [
        'hour' => ['گھنٹہ', 'گھنٹے'],
        'day' => ['دن', 'دن'],
        'week' => ['ہفتہ', 'ہفتے'],
        'month' => ['مہینہ', 'مہینے'],
        'year' => ['سال', 'سال'],
        'session' => ['سیشن', 'سیشن'],
    ];

    /** Whether a phrase has its words in a language's lang/<locale>.json. */
    private static function has(string $arabic, string $locale): bool
    {
        return app('translator')->hasForLocale($arabic, $locale);
    }

    /** The phrase in a language, then in English, then as it is. */
    private static function phrase(string $arabic, string $locale): string
    {
        foreach (array_unique([$locale, 'en']) as $l) {
            if (self::has($arabic, $l)) {
                return (string) __($arabic, [], $l);
            }
        }

        return $arabic;
    }
}
