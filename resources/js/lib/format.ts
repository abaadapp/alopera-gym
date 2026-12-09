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
    return `https://wa.me/${value ?? ''}${text ? `?text=${encodeURIComponent(text)}` : ''}`;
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

/** For searching: Arabic-Indic digits as digits, the interchangeable letters folded and Latin in lower case, so «احمد» finds «أحمد». */
/** «إضافة واحدة»، «إضافتان»، «3 إضافات»، «11 إضافة». */
export function addonCount(value: number): string {
    if (currentLocale() === 'en') return `${number(value)} ${value === 1 ? 'add-on' : 'add-ons'}`;
    if (currentLocale() === 'ur') return `${number(value)} ایڈ آن`;
    if (value === 1) return 'إضافة واحدة';
    if (value === 2) return 'إضافتان';
    return `${number(value)} ${value >= 3 && value <= 10 ? 'إضافات' : 'إضافة'}`;
}

/** An Arabic count of a noun: «صنف واحد»، «صنفان»، «3 أصناف»، «11 صنفًا»، «100 صنف». */
function arabicCount(value: number, [one, two, few, many, hundred]: [string, string, string, string, string]): string {
    if (value === 1) return one;
    if (value === 2) return two;
    const rest = value % 100;
    return `${number(value)} ${rest >= 3 && rest <= 10 ? few : rest >= 11 ? many : hundred}`;
}

/**
 * A point-of-sale basket's size (QA FIN-10): its lines (أصناف), and the pieces in them when they are more — «صنفان · 3 قطع».
 * The panel's Arabic only (the till is never on the English or Urdu website).
 */
export function basketCount(lines: number, pieces: number): string {
    if (lines === 0) return 'لا أصناف';
    const items = arabicCount(lines, ['صنف واحد', 'صنفان', 'أصناف', 'صنفًا', 'صنف']);
    return pieces > lines ? `${items} · ${arabicCount(pieces, ['قطعة واحدة', 'قطعتان', 'قطع', 'قطعة', 'قطعة'])}` : items;
}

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
