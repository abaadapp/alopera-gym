/** Formatting helpers. Amounts are strings with 3 decimals (OMR has 1000 baisa). On the English and Urdu website and
 * portal (lib/locale) dates, times, day counts and the currency are written in that language; everywhere else as before. */
import { currentLocale } from '@/lib/locale';

export function money(value: string | number | null | undefined, currency = 'OMR'): string {
    const n = Number(value ?? 0);
    const formatted = new Intl.NumberFormat('en-US', { minimumFractionDigits: 3, maximumFractionDigits: 3 }).format(Number.isFinite(n) ? n : 0);
    return `${formatted} ${currencyLabel(currency)}`;
}

export function currencyLabel(currency: string): string {
    if (currentLocale() !== 'ar') return currency;
    return ({ OMR: 'ر.ع', SAR: 'ر.س', AED: 'د.إ', KWD: 'د.ك', QAR: 'ر.ق', BHD: 'د.ب' } as Record<string, string>)[currency] ?? currency;
}

export function number(value: number | string | null | undefined, digits = 0): string {
    return new Intl.NumberFormat('en-US', { maximumFractionDigits: digits }).format(Number(value ?? 0));
}

const MONTHS_EN = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const dayFmtEn = new Intl.DateTimeFormat('en-GB', { weekday: 'long', day: 'numeric', month: 'long' });
const MONTHS_UR = ['جنوری', 'فروری', 'مارچ', 'اپریل', 'مئی', 'جون', 'جولائی', 'اگست', 'ستمبر', 'اکتوبر', 'نومبر', 'دسمبر'];
const WEEKDAYS_UR = ['اتوار', 'پیر', 'منگل', 'بدھ', 'جمعرات', 'جمعہ', 'ہفتہ'];

export const MONTHS = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
const dayFmt = new Intl.DateTimeFormat('ar-OM-u-nu-latn', { weekday: 'long', day: 'numeric', month: 'long' });

/**
 * A day as the server reads it (YYYY-MM-DD), on the device's own calendar. toISOString() gives the UTC day, which in
 * Muscat is still yesterday until 04:00 (and last month on the 1st).
 */
export function isoDate(d: Date = new Date()): string {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

export function date(value: string | null | undefined): string {
    if (!value) return '—';
    const d = new Date(value.length <= 10 ? `${value}T00:00:00` : value.replace(' ', 'T'));
    // Written out rather than by Intl: Safari's Arabic puts a comma before the year («1 أكتوبر، 2026») that Chrome does not.
    if (Number.isNaN(d.getTime())) return value;
    const months = { ar: MONTHS, en: MONTHS_EN, ur: MONTHS_UR }[currentLocale()];
    return `${d.getDate()} ${months[d.getMonth()]} ${d.getFullYear()}`;
}

export function dayName(value: string): string {
    const d = new Date(value.length <= 10 ? `${value}T00:00:00` : value.replace(' ', 'T'));
    // Urdu written out: not every browser has Urdu's day and month names.
    if (currentLocale() === 'ur') return `${WEEKDAYS_UR[d.getDay()]} ${d.getDate()} ${MONTHS_UR[d.getMonth()]}`;
    return (currentLocale() === 'en' ? dayFmtEn : dayFmt).format(d);
}

export function time(value: string | null | undefined): string {
    if (!value) return '';
    const t = value.length > 5 ? value.slice(11, 16) || value.slice(0, 5) : value;
    const [h, m] = t.split(':').map(Number);
    // AM / PM on the English and Urdu pages, as Urdu readers write the time.
    const en = currentLocale() !== 'ar';
    const suffix = h >= 12 ? (en ? 'PM' : 'م') : en ? 'AM' : 'ص';
    const hh = h % 12 === 0 ? 12 : h % 12;
    return `${hh}:${String(m).padStart(2, '0')} ${suffix}`;
}

export const WEEKDAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

/**
 * The day before a clock time, when it is not today on this device: «غدًا »، «أمس » or the date, so «حتى 13:49»
 * after midnight reads «حتى غدًا 13:49». Empty for today.
 */
export function dayPrefix(iso: string | null | undefined, now: Date = new Date()): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const day = (x: Date) => Date.UTC(x.getFullYear(), x.getMonth(), x.getDate()) / 86400000;
    const diff = day(d) - day(now);
    if (diff === 0) return '';
    if (diff === 1) return 'غدًا ';
    if (diff === -1) return 'أمس ';
    return `${date(isoDate(d))} `;
}

/**
 * A stored phone (international digits, 96891234567) as people read it. One «+» whatever was stored: an employee's
 * number was kept as typed («+968…») before it was normalized. Something with no digits at all is shown as it is.
 */
export function phone(value: string | null | undefined): string {
    if (!value) return '';
    if (!/\d/.test(value)) return value;
    const v = value.trim().replace(/^\++/, '');
    const digits = v.replace(/[\s-]/g, '');
    if (digits.startsWith('968') && digits.length === 11 && /^\d+$/.test(digits)) return `+968 ${digits.slice(3, 7)} ${digits.slice(7)}`;
    return `+${v}`;
}

export function whatsappUrl(value: string | null | undefined, text = ''): string {
    // WhatsApp's own address: wa.me does not resolve on the club's network, so its links opened an empty tab (2026-12-10).
    const phone = (value ?? '').replace(/\D+/g, '');
    const query = [phone && `phone=${phone}`, text && `text=${encodeURIComponent(text)}`].filter(Boolean).join('&');
    return `https://api.whatsapp.com/send${query ? `?${query}` : ''}`;
}

/** Day counts with Arabic number agreement: «يوم واحد»، «يومين»، «3 أيام»، «12 يومًا». */
export function dayCount(value: number | null | undefined): string {
    const n = Number(value ?? 0);
    if (currentLocale() === 'en') return `${n} ${n === 1 ? 'day' : 'days'}`;
    if (currentLocale() === 'ur') return `${n} دن`;
    if (n === 1) return 'يوم واحد';
    if (n === 2) return 'يومين';
    if (n >= 3 && n <= 10) return `${n} أيام`;
    return n === 0 ? '0 يوم' : `${n} يومًا`;
}

/**
 * A count with Arabic number agreement, for the panel: 1 and 2 by their own words («مرة واحدة»، «مرتان»), 3–10 with the
 * plural («3 مرات»), 11–99 with the singular in the accusative («11 حجزًا»), and a round hundred with the plain singular
 * («100 حجز»); past 100 by the last two digits («103 حجوزات»، «102 حجز»). 0 takes the plain singular.
 */
export function arabicCount(value: number | null | undefined, forms: { one: string; two: string; few: string; many: string; hundred?: string }): string {
    const n = Math.trunc(Number(value ?? 0));
    if (n === 1) return forms.one;
    if (n === 2) return forms.two;
    const tail = n % 100;
    if (tail >= 3 && tail <= 10) return `${number(n)} ${forms.few}`;
    if (tail >= 11) return `${number(n)} ${forms.many}`;
    return `${number(n)} ${forms.hundred ?? forms.many}`;
}

/** «مرة واحدة»، «مرتان»، «3 مرات»، «11 مرة». */
export const timesCount = (n: number | null | undefined) => arabicCount(n, { one: 'مرة واحدة', two: 'مرتان', few: 'مرات', many: 'مرة' });

/** Members are women: «مشتركة واحدة»، «مشتركتان»، «3 مشتركات»، «11 مشتركة». */
export const memberCount = (n: number | null | undefined) => arabicCount(n, { one: 'مشتركة واحدة', two: 'مشتركتان', few: 'مشتركات', many: 'مشتركة' });

/** «حجز واحد»، «حجزان»، «3 حجوزات»، «11 حجزًا»، «100 حجز». */
export const bookingCount = (n: number | null | undefined) => arabicCount(n, { one: 'حجز واحد', two: 'حجزان', few: 'حجوزات', many: 'حجزًا', hundred: 'حجز' });

/** «جلسة واحدة»، «جلستان»، «8 جلسات»، «12 جلسة». */
export const packageSessions = (n: number | null | undefined) => arabicCount(n, { one: 'جلسة واحدة', two: 'جلستان', few: 'جلسات', many: 'جلسة' });

/** «إضافة واحدة»، «إضافتان»، «3 إضافات»، «11 إضافة». */
export function addonCount(value: number): string {
    if (currentLocale() === 'en') return `${number(value)} ${value === 1 ? 'add-on' : 'add-ons'}`;
    if (currentLocale() === 'ur') return `${number(value)} ایڈ آن`;
    if (value === 1) return 'إضافة واحدة';
    if (value === 2) return 'إضافتان';
    return `${number(value)} ${value >= 3 && value <= 10 ? 'إضافات' : 'إضافة'}`;
}

/**
 * A point-of-sale basket's size (QA FIN-10): its lines (أصناف), and the pieces in them when they are more — «صنفان · 3 قطع».
 * The panel's Arabic only (the till is never on the English or Urdu website).
 */
export function basketCount(lines: number, pieces: number): string {
    if (lines === 0) return 'لا أصناف';
    const items = arabicCount(lines, { one: 'صنف واحد', two: 'صنفان', few: 'أصناف', many: 'صنفًا', hundred: 'صنف' });
    return pieces > lines ? `${items} · ${arabicCount(pieces, { one: 'قطعة واحدة', two: 'قطعتان', few: 'قطع', many: 'قطعة' })}` : items;
}

/** For searching: Arabic-Indic digits as digits, the interchangeable letters folded and Latin in lower case, so «احمد» finds «أحمد». */
export function fold(text: string): string {
    return text
        .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
        .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
        .replace(/[أإآ]/g, 'ا').replace(/ى/g, 'ي').replace(/ة/g, 'ه')
        .toLowerCase()
        .trim();
}

/**
 * `today` (a Y-m-d the server sends: the club's day, Asia/Muscat) and the days after it. Day arithmetic in UTC, so
 * the phone's own clock and time zone change nothing.
 */
export function week(today: string, length = 7): string[] {
    const [y, m, d] = today.split('-').map(Number);
    return Array.from({ length }, (_, i) => new Date(Date.UTC(y, m - 1, d + i)).toISOString().slice(0, 10));
}
