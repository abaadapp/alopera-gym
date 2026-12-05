import type { FormEvent, ReactNode } from 'react';
import { Head, useForm } from '@inertiajs/react';
import { CalendarDays, Gift, Smartphone } from 'lucide-react';
import PortalLayout from '@/Layouts/PortalLayout';
import type { SiteInfo } from '@/Layouts/SiteLayout';
import { GiftArt, type GiftCardData } from '@/Components/Site/Gift';
import { date } from '@/lib/format';
import { useT } from '@/lib/i18n';

interface Props {
    site: SiteInfo;
    seo: { title: string };
    gift: GiftCardData;
    token: string;
    /** The first and last day she may start on (today, and the furthest the gift allows). */
    min: string;
    max: string;
    /** The day after her current membership when it falls in the window, else today. */
    suggested: string;
    /** The last day her current membership covers, if she has one. */
    covered_until: string | null;
    member_name: string;
    /** The gift is tied to another number than her account's: said up front, and nothing is offered to confirm. */
    not_recipient: boolean;
    /** False for a training or nutrition package: it starts the day it is taken, no date to pick. */
    choose_start?: boolean;
}

/**
 * The recipient, signed in: the gift, the day her membership starts, a review, and her confirmation. A gift meant for
 * another number shows why it cannot be taken here instead (the server refuses it anyway).
 */
export default function GiftRedeem({ site, seo, gift, token, min, max, suggested, covered_until, not_recipient, choose_start = true }: Props) {
    const t = useT();
    // A package starts the day it is taken (the server decides it): nothing to pick.
    const form = useForm({ starts_on: choose_start ? suggested : '' });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (not_recipient) return;
        form.post(route('portal.gift.redeem.store', { token }), { preserveScroll: true });
    };

    return (
        <PortalLayout site={site} title={seo.title}>
            <Head>
                {/* The secret link is never passed on to another site. */}
                <meta name="referrer" content="no-referrer" />
            </Head>
            <form onSubmit={submit} className="mx-auto flex max-w-2xl flex-col gap-5">
                <h2 className="m-0 flex items-center gap-2 text-xl font-semibold"><Gift className="size-5 text-brand" /> {t('استلام الهدية')}</h2>

                <GiftArt gift={gift} compact />

                {not_recipient ? (
                    <div role="alert" className="flex items-start gap-3 rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3.5 text-[15px] leading-7 text-amber-900">
                        <Smartphone className="mt-1 size-5 shrink-0" />
                        <p className="m-0">{t('هذه الهدية مخصصة لرقم جوال آخر. استلميها بالحساب المسجّل برقم المستلمة، أو اطلبي تفعيلها من استقبال النادي.')}</p>
                    </div>
                ) : (
                    <>
                        {choose_start ? (
                        <section className="flex flex-col gap-3 rounded-3xl border border-line bg-white p-5 sm:p-6">
                            <label htmlFor="gift-starts-on" className="flex items-center gap-2 text-base font-semibold">
                                <CalendarDays className="size-5 text-brand" /> {t('اختاري تاريخ بدء الاشتراك')}
                            </label>
                            {covered_until && <p className="m-0 text-sm leading-6 text-muted">{t('اشتراككِ الحالي يغطي حتى :date، فاختاري يومًا بعده.', { date: date(covered_until) })}</p>}
                            <input
                                id="gift-starts-on"
                                type="date"
                                min={min}
                                max={max}
                                value={form.data.starts_on}
                                onChange={(e) => form.setData('starts_on', e.target.value)}
                                aria-invalid={!!errors.starts_on}
                                required
                                className="h-[52px] w-full min-w-0 rounded-2xl border border-line bg-white px-4 text-base outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 aria-[invalid=true]:border-red-500"
                            />
                            <p className="m-0 text-[13px] text-muted">{t('من :min حتى :max', { min: date(min), max: date(max) })}</p>
                            {errors.starts_on && <p className="m-0 text-sm text-red-600">{errors.starts_on}</p>}
                        </section>
                        ) : (
                            <p className="m-0 flex items-start gap-2 rounded-3xl border border-line bg-white p-5 text-[15px] leading-7 sm:p-6">
                                <CalendarDays className="mt-1 size-5 shrink-0 text-brand" />
                                {t('تبدأ الباقة اليوم عند تأكيد الاستلام، وتُحسب صلاحيتها من اليوم.')}
                            </p>
                        )}

                        <section className="flex flex-col gap-2.5 rounded-3xl border border-line bg-white p-5 sm:p-6">
                            <h3 className="m-0 mb-1 text-base font-semibold">{t('مراجعة')}</h3>
                            {gift.kind_label && <Row k={t('نوع الهدية')} v={gift.kind_label} />}
                            <Row k={t('الباقة')} v={gift.plan_name} />
                            {gift.duration_label && <Row k={choose_start ? t('المدة') : t('الجلسات والصلاحية')} v={gift.duration_label} />}
                            <Row k={t('تاريخ البدء')} v={choose_start ? (form.data.starts_on ? date(form.data.starts_on) : '—') : t('اليوم')} />
                            <p className="m-0 mt-1 rounded-2xl bg-brand-50 px-4 py-2.5 text-center text-sm font-medium text-brand-700">{t('دون أي مبلغ إضافي')}</p>
                        </section>

                        {errors.error && <p role="alert" className="m-0 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{errors.error}</p>}

                        <button
                            type="submit"
                            disabled={form.processing || (choose_start && !form.data.starts_on)}
                            className="inline-flex h-[54px] items-center justify-center gap-2 rounded-full bg-[var(--site-gold)] px-6 text-base font-bold text-[var(--site-ink)] transition-colors hover:bg-[#DDB85C] disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <Gift className="size-5" /> {form.processing ? t('جارٍ التأكيد…') : t('تأكيد استلام الهدية')}
                        </button>
                    </>
                )}
            </form>
        </PortalLayout>
    );
}

function Row({ k, v }: { k: ReactNode; v: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-4 text-[15px]">
            <span className="min-w-0 text-muted">{k}</span>
            <span className="min-w-0 text-end font-medium">{v}</span>
        </div>
    );
}
