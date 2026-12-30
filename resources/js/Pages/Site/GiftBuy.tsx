import { useState, type FormEvent, type ReactNode } from 'react';
import { useForm } from '@inertiajs/react';
import { AlertCircle, Gift, Lock, MessageCircle, ShieldCheck, Store } from 'lucide-react';
import SiteLayout, { type SiteInfo } from '@/Layouts/SiteLayout';
import { GiftTermsList, displayPhone, isWhatsAppNumber, normalizePhone, type GiftTermsData } from '@/Components/Site/Gift';
import { phrase } from '@/Components/Site/ui';
import { useCurrency } from '@/hooks/useShared';
import { cn } from '@/lib/cn';
import { useCarryOver } from '@/lib/carry-over';
import { date, dayCount, money } from '@/lib/format';
import { useLocale, useT } from '@/lib/i18n';
import { planAccess, say } from '@/lib/plan-access';
import type { PlanData } from './Plans';

/** A training or nutrition package offered as a gift (package gifts), in the page's language. */
export interface GiftPackageData {
    id: number;
    kind: 'training' | 'nutrition';
    kind_label: string;
    name: string;
    description: string | null;
    price: string;
    sessions_count: number;
    session_minutes: number;
    validity_days: number | null;
}

interface Props {
    site: SiteInfo;
    seo: { title: string };
    /** What is given: a membership plan, or (package gifts) a training / nutrition package. One of the two. */
    plan: PlanData | null;
    package?: GiftPackageData | null;
    /** The total as the gift's invoice will be issued: the plan's price and its tax, nothing else. */
    summary: { price: string; tax: string; tax_rate: number; total: string };
    onlinePayments: boolean;
    /** The gift is sent to her WhatsApp: not possible while the club's WhatsApp is not connected. */
    whatsapp: { available: boolean; refusal: string | null };
    terms: GiftTermsData;
    /** The recipient's WhatsApp language to start with: the page's. The giver may pick the other one. */
    message_language: 'ar' | 'en';
}

/** The message's languages, each named in its own language (no flags: a language is not a country). */
const LANGUAGES: { value: 'ar' | 'en'; label: string; code: string }[] = [
    { value: 'ar', label: 'العربية', code: 'AR' },
    { value: 'en', label: 'English', code: 'EN' },
];

export const giftInput = 'h-[52px] w-full min-w-0 rounded-2xl border border-[rgba(22,19,15,0.18)] bg-white px-4 text-base text-[var(--site-ink)] outline-none placeholder:text-[#9A9284] focus:border-[var(--site-gold)] focus:ring-2 focus:ring-[var(--site-gold)]/25 aria-[invalid=true]:border-[#A33A22]';

export function GiftField({ label, error, hint, required, children, className }: { label: string; error?: string; hint?: ReactNode; required?: boolean; children: ReactNode; className?: string }) {
    return (
        <label className={cn('flex min-w-0 flex-col gap-1.5', className)}>
            <span className="text-sm font-semibold">{label}{required && <span className="text-[var(--site-accent)]"> *</span>}</span>
            {children}
            {error ? <span className="text-sm text-[#A33A22]">{error}</span> : hint && <span className="text-[13px] text-[#7A7060]">{hint}</span>}
        </label>
    );
}

/** The giver's word that the number is right and its owner agrees to the club's message: asked with every number typed. */
export function GiftConsent({ checked, onChange, error, className }: { checked: boolean; onChange: (v: boolean) => void; error?: string; className?: string }) {
    const t = useT();
    return (
        <label className={cn('flex cursor-pointer items-start gap-3 text-[15px] leading-6', className)}>
            <input type="checkbox" name="recipient_consent" checked={checked} onChange={(e) => onChange(e.target.checked)} className="mt-0.5 size-5 shrink-0 accent-[#C9A042]" aria-invalid={!!error} required />
            <span className="flex flex-col">
                <span className="font-semibold">{t('الرقم صحيح، والمستلمة موافقة على أن يصلها من النادي رسالة على واتساب.')}</span>
                {error && <span className="text-sm text-[#A33A22]">{error}</span>}
            </span>
        </label>
    );
}

export function GiftAlert({ children }: { children: ReactNode }) {
    return (
        <div role="alert" className="flex items-start gap-3 rounded-2xl border border-[#A33A22]/30 bg-[#FBEDEA] px-4 py-3 text-[15px] leading-7 text-[#7A2A18]">
            <AlertCircle className="mt-1 size-5 shrink-0" />
            <p className="m-0">{children}</p>
        </div>
    );
}

/**
 * «إهداء هذه الباقة»: the giver's details (and whether to hide their name from the recipient), the recipient's name and
 * WhatsApp number (required: the gift is sent there), the language of her WhatsApp message (the giver's choice, not the
 * page's), the gift's conditions, its expiry and no-refund policy to agree to, and the total. No free-text message. Next comes the
 * review of the number and the payment (GiftVerify), then the gateway. No account is needed. The gift is usable —
 * and sent — only once the gateway's signed confirmation paid it.
 */
export default function GiftBuy({ site, seo, plan, package: pkg = null, summary, onlinePayments, whatsapp, terms, message_language }: Props) {
    const currency = useCurrency();
    const t = useT();
    const english = useLocale() === 'en';
    const form = useForm({
        giver_name: '',
        giver_phone: '',
        giver_email: '',
        recipient_name: '',
        recipient_phone: '',
        message_language,
        is_anonymous: false,
        recipient_consent: false,
        accept_terms: false,
        website: '',
    });
    // Whether the giver picked the message's language: until then it follows the page's, also after a language switch.
    const [picked, setPicked] = useState(false);
    const pickLanguage = (value: 'ar' | 'en') => {
        setPicked(true);
        form.setData('message_language', value);
    };

    // What was typed survives the language switch (never the honeypot); the message's language only once picked.
    useCarryOver('gift', { ...form.data, language_picked: picked }, (saved) => {
        const { language_picked, ...rest } = saved;
        if (language_picked) setPicked(true);
        else delete rest.message_language;
        form.setData((d) => ({ ...d, ...rest }));
    });

    const errors = form.errors as Record<string, string | undefined>;
    const access = plan ? planAccess(plan) : { included: [], notes: [] };
    const itemName = pkg ? pkg.name : plan?.name ?? '';

    const ready = onlinePayments && whatsapp.available;
    // The number as it will be used, shown back to check it; its shape only (never proof of a WhatsApp account).
    const typed = normalizePhone(form.data.recipient_phone);
    const shapeOk = isWhatsAppNumber(typed);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!ready) return;
        form.post(pkg ? route('site.gift.package.store', { package: pkg.id }) : route('site.gift.store', { plan: plan?.id }), { preserveScroll: true });
    };

    return (
        <SiteLayout site={site} seoTitle={seo.title}>
            <div className="bg-[var(--site-surface)]">
                <form onSubmit={submit} className="mx-auto flex max-w-2xl flex-col gap-5 px-4 pt-8 pb-16 sm:px-6 sm:pt-12">
                    <div className="hidden" aria-hidden="true">
                        <label>Website<input tabIndex={-1} autoComplete="off" value={form.data.website} onChange={(e) => form.setData('website', e.target.value)} /></label>
                    </div>

                    <header className="flex flex-col gap-1.5">
                        <span className="inline-flex items-center gap-2 text-sm font-semibold text-[var(--site-accent)]"><Gift className="size-4" /> {t('إهداء باقة')}</span>
                        <h1 className="m-0 text-[clamp(26px,6vw,36px)] leading-tight font-bold">{t('إهداء :plan', { plan: itemName })}</h1>
                        <p className="m-0 text-[15px] text-[#5E5648]">{pkg
                            ? t('بعد تأكيد الدفع نرسل الهدية مباشرة إلى واتساب المستلمة، وتبدأ الباقة يوم تستلمها.')
                            : t('بعد تأكيد الدفع نرسل الهدية مباشرة إلى واتساب المستلمة، وتختار يوم بدء اشتراكها.')}</p>
                    </header>

                    {/* The package, as it will be given: its sessions, their length and how long it runs once taken. */}
                    {pkg && (
                        <section className="flex flex-col gap-2 rounded-[24px] bg-[#1A1612] p-5 text-white sm:p-6">
                            <span className="text-xs font-semibold tracking-wide text-[#C9A042]">{pkg.kind_label}</span>
                            <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <span className="text-xl font-bold break-words">{pkg.name}</span>
                                <span className="text-lg font-bold num">{money(pkg.price, currency)}</span>
                            </div>
                            <span className="text-sm text-[#CFC7B8]">
                                {phrase(t(':n جلسات × :m دقيقة'), { n: <span className="num">{pkg.sessions_count}</span>, m: <span className="num">{pkg.session_minutes}</span> })}
                                {pkg.validity_days ? <> · {phrase(t('صالحة :n يومًا من الاستلام'), { n: <span className="num">{pkg.validity_days}</span> })}</> : null}
                            </span>
                            {pkg.description && <span className="text-[13px] text-[#9A9284]">{pkg.description}</span>}
                        </section>
                    )}

                    {/* The plan, as it will be given. */}
                    {plan && (
                    <section className="flex flex-col gap-2 rounded-[24px] bg-[#1A1612] p-5 text-white sm:p-6">
                        <span className="text-xs font-semibold tracking-wide text-[#C9A042]">{plan.type_label}</span>
                        <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                            <span className="text-xl font-bold break-words">{plan.name}</span>
                            <span className="text-lg font-bold num">{money(plan.price, currency)}</span>
                        </div>
                        <span className="text-sm text-[#CFC7B8]">{t('المدة')}: {plan.duration_label}</span>
                        {access.included.length > 0 && <span className="text-sm text-[#E9DFC8]">{access.included.map((x) => say(x, t, english)).join(' · ')}</span>}
                        {access.notes.map((x, i) => <span key={i} className="text-[13px] text-[#9A9284]">{say(x, t, english)}</span>)}
                    </section>
                    )}

                    {onlinePayments && !whatsapp.available && (
                        <div role="status" className="flex items-start gap-3 rounded-2xl bg-white px-5 py-4 text-[15px] leading-7 ring-1 ring-[rgba(26,22,18,0.08)]">
                            <MessageCircle className="mt-1 size-5 shrink-0 text-[#8A6A1F]" />
                            <p className="m-0">{whatsapp.refusal ?? t('تأكيد رقم واتساب المستلمة غير متاح حاليًا، فلا يمكن شراء الهدية من الموقع الآن. يمكن شراؤها من استقبال النادي.')}</p>
                        </div>
                    )}

                    {!onlinePayments && (
                        <div role="status" className="flex items-start gap-3 rounded-2xl bg-white px-5 py-4 text-[15px] leading-7 ring-1 ring-[rgba(26,22,18,0.08)]">
                            <Store className="mt-1 size-5 shrink-0 text-[#8A6A1F]" />
                            <p className="m-0">{t('الدفع الإلكتروني غير متاح حاليًا. يمكن شراء الهدية من استقبال النادي.')}</p>
                        </div>
                    )}

                    <section className="grid gap-4 rounded-[24px] bg-white p-5 ring-1 ring-[rgba(26,22,18,0.08)] sm:grid-cols-2 sm:p-7">
                        <GiftField label={t('اسمك (المُهدي)')} error={errors.giver_name} required className="sm:col-span-2">
                            <input className={giftInput} value={form.data.giver_name} onChange={(e) => form.setData('giver_name', e.target.value)} maxLength={120} autoComplete="name" aria-invalid={!!errors.giver_name} required />
                        </GiftField>
                        <label className="-mt-1 flex cursor-pointer items-start gap-3 text-[15px] leading-6 sm:col-span-2">
                            <input type="checkbox" name="is_anonymous" checked={form.data.is_anonymous} onChange={(e) => form.setData('is_anonymous', e.target.checked)} className="mt-0.5 size-5 shrink-0 accent-[#C9A042]" />
                            <span className="flex flex-col">
                                <span className="font-semibold">{t('إخفاء اسمي عن مستلمة الهدية')}</span>
                                <span className="text-[13px] text-[#7A7060]">{t('تقرأ المستلمة «شخص يفضّل عدم ذكر اسمه» بدل اسمك، في الرسالة وبطاقة الهدية. يبقى اسمك في فاتورتك لدى النادي.')}</span>
                            </span>
                        </label>
                        <GiftField label={t('رقم هاتفك للتواصل')} error={errors.giver_phone} hint={t('لا يظهر في بطاقة الهدية.')} required>
                            <input className={cn(giftInput, 'text-start')} type="tel" inputMode="tel" dir="ltr" value={form.data.giver_phone} onChange={(e) => form.setData('giver_phone', e.target.value)} maxLength={32} autoComplete="tel" placeholder="9XXXXXXX" aria-invalid={!!errors.giver_phone} required />
                        </GiftField>
                        <GiftField label={t('بريدك الإلكتروني (اختياري)')} error={errors.giver_email}>
                            <input className={cn(giftInput, 'text-start')} type="email" inputMode="email" dir="ltr" value={form.data.giver_email} onChange={(e) => form.setData('giver_email', e.target.value)} maxLength={190} autoComplete="email" aria-invalid={!!errors.giver_email} />
                        </GiftField>
                        <GiftField label={t('اسم المستلمة')} error={errors.recipient_name} required className="sm:col-span-2">
                            <input className={giftInput} value={form.data.recipient_name} onChange={(e) => form.setData('recipient_name', e.target.value)} maxLength={120} autoComplete="off" aria-invalid={!!errors.recipient_name} required />
                        </GiftField>
                        <GiftField
                            label={t('رقم واتساب المستلمة')}
                            required
                            className="sm:col-span-2"
                            error={errors.recipient_phone}
                            hint={
                                form.data.recipient_phone.trim() === '' ? t('نرسل الهدية إلى واتساب هذا الرقم فور تأكيد الدفع.')
                                    : shapeOk ? phrase(t('سنرسل إلى: :number. تأكد أنه رقم واتساب المستلمة.'), { number: <bdi dir="ltr" className="font-semibold num">{displayPhone(typed)}</bdi> })
                                    : t('اكتب رقمًا عمانيًا يبدأ بـ 9 أو 7 (8 أرقام)، أو رقمًا دوليًا يبدأ بـ +.')
                            }
                        >
                            <span className="flex min-w-0 items-stretch gap-2" dir="ltr">
                                {!/^\s*(\+|00)/.test(form.data.recipient_phone) && <span className="inline-flex h-[52px] shrink-0 items-center rounded-2xl border border-[rgba(22,19,15,0.18)] bg-[#F6F3EE] px-3 text-base text-[#5E5648] num" aria-hidden>+968</span>}
                                <input className={cn(giftInput, 'text-start')} type="tel" inputMode="tel" dir="ltr" value={form.data.recipient_phone} onChange={(e) => form.setData('recipient_phone', e.target.value)} maxLength={32} autoComplete="off" placeholder="9XXXXXXX" required aria-invalid={!!errors.recipient_phone || (form.data.recipient_phone.trim() !== '' && !shapeOk)} aria-label={t('رقم واتساب المستلمة')} />
                            </span>
                        </GiftField>
                        <GiftConsent checked={form.data.recipient_consent} onChange={(v) => form.setData('recipient_consent', v)} error={errors.recipient_consent} className="sm:col-span-2" />
                        <fieldset className="m-0 flex min-w-0 flex-col gap-1.5 border-0 p-0 sm:col-span-2" aria-describedby="gift-language-hint">
                            <legend className="mb-1.5 p-0 text-sm font-semibold">{t('لغة رسالة الإهداء')}</legend>
                            <div role="radiogroup" aria-label={t('لغة رسالة الإهداء')} className="grid grid-cols-2 gap-2">
                                {LANGUAGES.map((l) => {
                                    const on = form.data.message_language === l.value;
                                    return (
                                        <label
                                            key={l.value}
                                            className={cn(
                                                'flex h-[52px] min-w-0 cursor-pointer items-center justify-center gap-2 rounded-2xl border px-3 text-base transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-[var(--site-gold)]/40',
                                                on ? 'border-[var(--site-gold)] bg-[#FBF6EA] font-bold text-[var(--site-ink)]' : 'border-[rgba(22,19,15,0.18)] bg-white text-[#5E5648] hover:border-[var(--site-gold)]/60',
                                            )}
                                        >
                                            <input type="radio" name="message_language" value={l.value} checked={on} onChange={() => pickLanguage(l.value)} className="sr-only" />
                                            <span dir="ltr" aria-hidden className={cn('rounded-md px-1.5 py-0.5 text-[11px] font-bold tracking-wide', on ? 'bg-[var(--site-gold)] text-[var(--site-ink)]' : 'bg-[#F6F3EE] text-[#7A7060]')}>{l.code}</span>
                                            <span lang={l.value} dir={l.value === 'ar' ? 'rtl' : 'ltr'}>{l.label}</span>
                                        </label>
                                    );
                                })}
                            </div>
                            {errors.message_language ? <span className="text-sm text-[#A33A22]">{errors.message_language}</span>
                                : <span id="gift-language-hint" className="text-[13px] text-[#7A7060]">{t('لغة رسالة واتساب التي تصل المستلمة. اختيارك لا يتغير بتغيير لغة الموقع.')}</span>}
                        </fieldset>
                    </section>

                    <section className="flex flex-col gap-4 rounded-[24px] bg-white p-5 ring-1 ring-[rgba(26,22,18,0.08)] sm:p-7">
                        <h2 className="m-0 text-base font-bold">{t('شروط الهدية')}</h2>
                        <GiftTermsList terms={terms} packageGift={!!pkg} />
                    </section>

                    {/* The expiry and no-refund policy, stated plainly before payment, and the agreement to it. */}
                    <section aria-labelledby="gift-policy" className="flex flex-col gap-3 rounded-[24px] border-2 border-[var(--site-gold)] bg-[#FBF6EA] p-5 sm:p-7">
                        <h2 id="gift-policy" className="m-0 flex items-center gap-2 text-lg font-bold"><ShieldCheck className="size-5 shrink-0 text-[#8A6A1F]" /> {t('سياسة الهدية')}</h2>
                        <ul className="m-0 flex list-disc flex-col gap-1.5 ps-5 text-[15px] leading-7 font-medium text-[var(--site-ink)] marker:text-[#8A6A1F]">
                            <li>
                                {phrase(t('صالحة للاستلام :days من تاريخ الدفع (حتى :date إن تمّ الدفع اليوم).', { days: dayCount(terms.redeem_days) }), {
                                    date: <strong className="font-bold">{date(terms.expires_if_paid_today)}</strong>,
                                })}
                            </li>
                            <li>{t('إذا انقضت المهلة دون استلامها تنتهي الهدية ولا تُردّ قيمتها.')}</li>
                            <li>{t('لا تُردّ قيمة الهدية بعد استلامها، ولا يُردّ جزء منها.')}</li>
                        </ul>
                        <label className="flex cursor-pointer items-start gap-3 border-t border-[#C9A042]/40 pt-4 text-[15px] leading-6">
                            <input type="checkbox" checked={form.data.accept_terms} onChange={(e) => form.setData('accept_terms', e.target.checked)} className="mt-0.5 size-5 shrink-0 accent-[#C9A042]" aria-invalid={!!errors.accept_terms} />
                            <span className="flex flex-col">
                                {phrase(t('أوافق على سياسة الهدية وشروطها و:terms'), {
                                    terms: <a href={route('site.terms')} target="_blank" rel="noopener" className="font-semibold text-[var(--site-accent)] underline underline-offset-4">{t('الشروط والأحكام')}</a>,
                                })}
                                {errors.accept_terms && <span className="text-sm text-[#A33A22]">{errors.accept_terms}</span>}
                            </span>
                        </label>
                    </section>

                    <section className="flex flex-col gap-2 rounded-[24px] bg-white p-5 ring-1 ring-[rgba(26,22,18,0.08)] sm:p-7">
                        <Line k={t('سعر الباقة')} v={money(summary.price, currency)} />
                        {Number(summary.tax) > 0 && (
                            <Line k={phrase(t('الضريبة (:rate)'), { rate: <span className="num">{Number(summary.tax_rate)}%</span> })} v={money(summary.tax, currency)} />
                        )}
                        <div className="mt-2 flex items-baseline justify-between gap-3 rounded-2xl bg-[#1A1612] px-5 py-4 text-white">
                            <span className="text-base font-semibold">{t('الإجمالي')}</span>
                            <span className="text-2xl font-bold num">{money(summary.total, currency)}</span>
                        </div>
                    </section>

                    {errors.error && <GiftAlert>{errors.error}</GiftAlert>}

                    <button
                        type="submit"
                        disabled={!ready || form.processing}
                        className="inline-flex h-[54px] items-center justify-center gap-2 rounded-full bg-[var(--site-gold)] px-6 text-base font-bold text-[var(--site-ink)] transition-colors hover:bg-[#DDB85C] disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        {form.processing ? t('جارٍ الإرسال…') : t('متابعة إلى المراجعة والدفع')}
                        {!form.processing && <Lock className="size-4" />}
                    </button>
                    <p className="m-0 flex items-center justify-center gap-1.5 text-center text-[13px] text-[#7A7060]"><Lock className="size-3.5" /> {t('الدفع عبر بوابة دفع آمنة، ولا نحفظ بيانات البطاقة.')}</p>
                </form>
            </div>
        </SiteLayout>
    );
}

function Line({ k, v }: { k: ReactNode; v: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-4 text-[15px]">
            <span className="min-w-0 text-[#5E5648]">{k}</span>
            <span className="min-w-0 text-end font-medium num">{v}</span>
        </div>
    );
}
