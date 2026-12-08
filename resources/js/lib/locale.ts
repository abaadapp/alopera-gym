/**
 * The language of the page being shown: Arabic (right to left) everywhere, English (left to right) on the English
 * website and portal (/en/...), Urdu (right to left) on the Urdu ones (/ur/...). Set from the shared `locale` prop on
 * every page (app.tsx), and read by the formatting helpers (dates, times, money) so they write in the page's language.
 * No dictionary here: see lib/i18n.ts.
 */
export type Locale = 'ar' | 'en' | 'ur';

let current: Locale = 'ar';

export function currentLocale(): Locale {
    return current;
}

export function toLocale(locale: unknown): Locale {
    return locale === 'en' || locale === 'ur' ? locale : 'ar';
}

/** Right to left: Arabic and Urdu. */
export function dirOf(locale: Locale): 'rtl' | 'ltr' {
    return locale === 'en' ? 'ltr' : 'rtl';
}

export function setLocale(locale: unknown): Locale {
    current = toLocale(locale);
    if (typeof document !== 'undefined') {
        document.documentElement.lang = current;
        document.documentElement.dir = dirOf(current);
    }
    return current;
}
