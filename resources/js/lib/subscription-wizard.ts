/**
 * «اشتراك جديد» (Pages/Gym/Subscriptions/Create): its steps, which fields each one holds — a server error sends the
 * user back to the first step holding one — and the phone check that finds a subscriber already registered with the
 * number typed. The server checks everything again; this only guides.
 */
import { isHealthError } from '@/lib/health';

export const WIZARD_STEPS = ['المشترك', 'الباقة', 'الملخص', 'الدفع'] as const;

const FIELD_STEP: Record<string, number> = {
    member_id: 0, full_name: 0, phone: 0, email: 0, gender: 0, date_of_birth: 0, national_id: 0,
    membership_plan_id: 1, mode: 1, starts_on: 1,
    coupon_code: 2, discount: 2, notes: 2,
    payment_method: 3, payment_reference: 3, method: 3, reference: 3,
};

/** The step showing this field: the health questions (health.<key>.answer…) are on the subscriber's. */
function fieldStep(key: string): number | undefined {
    return isHealthError(key) ? 0 : FIELD_STEP[key];
}

/** The first step holding one of these errors; an error of no field (the payment's, a closed drawer) stays on payment. */
export function stepForErrors(errors: Record<string, unknown>): number | null {
    const keys = Object.keys(errors).filter((k) => errors[k]);
    if (keys.length === 0) return null;
    return Math.min(...keys.map((k) => fieldStep(k) ?? WIZARD_STEPS.length - 1));
}

/** Errors no field of the page shows (a business rule's `error`, the drawer…): said at the top of the step. */
export function looseErrors(errors: Record<string, string | undefined>): string[] {
    return Object.entries(errors).filter(([k, v]) => v && fieldStep(k) === undefined).map(([, v]) => v as string);
}

/** How this screen is paid (no cash here, 2026-12-10). */
export type WizardMethod = 'link' | 'card' | 'bank_transfer';

/** The method chosen to start with: the WhatsApp payment link while online payment works, else none yet. */
export function defaultMethod(onlinePayments: boolean): WizardMethod | '' {
    return onlinePayments ? 'link' : '';
}

/** The last step's button, by how it is paid: a link sends; anything else records the money now. */
export function submitLabel(method: WizardMethod | ''): string {
    return method === 'link' ? 'إرسال رابط الدفع' : 'تأكيد الدفع والاشتراك';
}

const OMAN = '968';

/**
 * A phone as the server stores it (App\Core\Support\Phone::normalize): Arabic-Indic and Persian digits made Western,
 * everything else dropped, a leading 00 removed, and a local 8-digit Omani number given the country code.
 */
export function normalizePhone(phone: string): string {
    let digits = phone
        .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
        .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
        .replace(/\D+/g, '');
    if (digits.startsWith('00')) digits = digits.slice(2);
    if (digits.length === 8) digits = OMAN + digits;
    return digits;
}

/** Long enough to look up (the form's own rule asks for 8 digits at least). */
export function phoneReady(phone: string): boolean {
    return normalizePhone(phone).length >= 8;
}

/** The registered subscriber whose number is the one typed, among the search's hits, if any. */
export function samePhone<T extends { phone: string }>(typed: string, hits: T[]): T | null {
    const wanted = normalizePhone(typed);
    if (wanted.length < 8) return null;
    return hits.find((h) => normalizePhone(h.phone) === wanted) ?? null;
}

/**
 * How an existing subscriber's sale is made, as the member page's sell dialog decides it: one who has had a membership
 * renews (it starts when the current one ends, or today); one who never had one starts a new one from the day chosen.
 */
export function defaultMode(member: { membership?: unknown; has_memberships?: boolean } | null): 'new' | 'renewal' {
    return member && (member.has_memberships || member.membership) ? 'renewal' : 'new';
}
