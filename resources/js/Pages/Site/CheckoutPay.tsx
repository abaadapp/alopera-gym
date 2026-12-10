import { useState, type FormEvent } from 'react';
import { router, useForm } from '@inertiajs/react';
import { CheckCircle2, CreditCard, HeartPulse, Lock, XCircle } from 'lucide-react';
import SiteLayout, { type SiteInfo } from '@/Layouts/SiteLayout';
import HealthQuestionnaire from '@/Components/HealthQuestionnaire';
import { Button } from '@/Components/ui';
import { money } from '@/lib/format';
import { healthAnswers, healthErrors, healthPayload, type HealthQuestion } from '@/lib/health';
import { useT } from '@/lib/i18n';

interface Props {
    site: SiteInfo;
    seo: { title: string };
    state: 'open' | 'completed' | 'abandoned';
    name: string;
    plan: string | null;
    lines: { description: string; line_total: string }[];
    total: string | null;
    currency: string | null;
    invoice_url: string | null;
    start_url: string;
    /** The WhatsApp assistant's page only: where a discount code goes, and the one already applied. */
    coupon: { url: string; applied: string | null } | null;
    /** Her health answers before paying (when her file has none, or the link was sent for a new member). */
    health: { needed: boolean; questions: HealthQuestion[]; url: string };
}

/**
 * Her health questions, then on to Paymob in one press: the server keeps her answers (as hers) and opens the payment.
 * Nothing she or the club answered before is shown here: the page is opened by its address alone.
 */
function HealthStep({ health, busy }: { health: Props['health']; busy: boolean }) {
    const t = useT();
    const [answers, setAnswers] = useState(() => healthAnswers(health.questions));
    const [local, setLocal] = useState<Record<string, string>>({});
    const form = useForm({ health_notes: '', health_ack: false });
    const errors = { ...local, ...(form.errors as Record<string, string>) };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const missing = healthErrors(health.questions, answers, t);
        if (!form.data.health_ack) missing.health_ack = t('أكّدي صحة المعلومات الصحية.');
        setLocal(missing);
        if (Object.keys(missing).length > 0) {
            requestAnimationFrame(() => document.getElementById('health-step')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
            return;
        }
        form.transform((d) => ({ ...d, health: healthPayload(answers) }));
        form.post(health.url, { preserveScroll: true });
    };

    return (
        <form id="health-step" onSubmit={submit} noValidate className="scroll-mt-20 space-y-4">
            <div>
                <h2 className="m-0 flex items-center gap-2 text-lg font-bold"><HeartPulse className="size-5 text-[var(--site-accent)]" />{t('قبل الدفع: صحتكِ')}</h2>
                <p className="m-0 mt-1 text-sm text-muted">{t('أسئلة قصيرة لسلامتكِ أثناء التمرين، تُحفظ بسرّية لدى النادي.')}</p>
            </div>
            <HealthQuestionnaire
                tone="site"
                t={t}
                questions={health.questions}
                answers={answers}
                onChange={(a) => { setAnswers(a); setLocal((l) => Object.fromEntries(Object.entries(l).filter(([k]) => !k.startsWith('health.')))); }}
                errors={errors}
                notes={form.data.health_notes}
                onNotes={(v) => form.setData('health_notes', v)}
                ack={form.data.health_ack}
                onAck={(v) => { form.setData('health_ack', v); setLocal(({ health_ack: _gone, ...rest }) => rest); }}
            />
            <Button type="submit" className="w-full rounded-full" size="lg" icon={<CreditCard />} loading={busy || form.processing}>{t('متابعة إلى الدفع')}</Button>
        </form>
    );
}

/** A discount code: the server opens the same plan again with it and moves the page to the new amount. */
function CouponForm({ url, applied }: { url: string; applied: string | null }) {
    const t = useT();
    const form = useForm({ coupon_code: applied ?? '' });
    const apply = (e: FormEvent) => {
        e.preventDefault();
        form.post(url, { preserveScroll: true });
    };

    return (
        <form onSubmit={apply} className="space-y-1.5">
            <label htmlFor="coupon_code" className="text-sm font-semibold">{t('كود الخصم')}</label>
            <div className="flex gap-2">
                <input id="coupon_code" className="min-w-0 flex-1 rounded-full border border-line px-4 py-2.5 text-start uppercase" dir="ltr" value={form.data.coupon_code}
                    onChange={(e) => form.setData('coupon_code', e.target.value.toUpperCase())} autoCapitalize="characters" autoComplete="off" aria-invalid={!!form.errors.coupon_code} />
                <Button type="submit" variant="outline" className="rounded-full" loading={form.processing} disabled={!form.data.coupon_code.trim()}>{t('تطبيق')}</Button>
            </div>
            {form.errors.coupon_code
                ? <p className="m-0 text-sm text-[#A33A22]">{form.errors.coupon_code}</p>
                : applied && <p className="m-0 text-sm text-emerald-700">{t('كود الخصم :code مطبّق', { code: applied })}</p>}
        </form>
    );
}

/**
 * A payment link reception sent for a membership: what it pays for and how much, and one button to Paymob's secure
 * page. Nothing is sold until the money is confirmed; then the paid invoice and the activation reach her on WhatsApp.
 */
export default function CheckoutPay({ site, seo, state, name, plan, lines, total, currency, invoice_url, start_url, coupon, health }: Props) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const cur = currency ?? 'OMR';

    const pay = () => {
        setBusy(true);
        router.post(start_url, {}, { onFinish: () => setBusy(false) });
    };

    return (
        <SiteLayout site={site} seoTitle={seo.title}>
            <section className="mx-auto max-w-xl px-4 py-8 sm:py-12">
                <div className="overflow-hidden rounded-[2rem] border border-line bg-white shadow-xl shadow-brand/5">
                    <div className="bg-[var(--site-ink)] px-6 py-8 text-white">
                        <p className="text-sm text-white/75">{name ? t('مرحبًا :name', { name }) : t('مرحبًا')}</p>
                        <h1 className="mt-1 text-2xl font-bold">{plan ? t('اشتراكك في :plan', { plan }) : t('اشتراكك')}</h1>
                        {total && state === 'open' && <p className="num mt-3 text-3xl font-bold text-[var(--site-gold)]">{money(total, cur)}</p>}
                    </div>

                    <div className="space-y-5 p-6">
                        {state === 'open' && (
                            <>
                                <ul className="divide-y divide-line text-sm">
                                    {lines.map((l, i) => (
                                        <li key={i} className="flex justify-between gap-3 py-2.5"><span>{l.description}</span><span className="num shrink-0">{money(l.line_total, cur)}</span></li>
                                    ))}
                                </ul>
                                {coupon && <CouponForm key={coupon.applied ?? ''} url={coupon.url} applied={coupon.applied} />}
                                {health.needed
                                    ? <HealthStep health={health} busy={busy} />
                                    : <Button className="w-full rounded-full" size="lg" icon={<CreditCard />} loading={busy} onClick={pay}>{t('ادفعي الآن')}</Button>}
                                <p className="flex items-center justify-center gap-1.5 text-center text-xs text-muted"><Lock className="size-3.5" />{t('يتفعّل اشتراكك فور تأكيد الدفع، وتصلك الفاتورة على واتساب.')}</p>
                            </>
                        )}
                        {state === 'completed' && (
                            <div className="space-y-4 text-center">
                                <CheckCircle2 className="mx-auto size-12 text-emerald-500" />
                                <p className="font-semibold">{t('تم الدفع وتفعيل اشتراكك. شكرًا لك!')}</p>
                                {invoice_url && <Button variant="outline" href={invoice_url} className="rounded-full">{t('عرض الفاتورة والإيصال')}</Button>}
                            </div>
                        )}
                        {state === 'abandoned' && (
                            <div className="space-y-3 text-center">
                                <XCircle className="mx-auto size-12 text-red-500" />
                                <p className="font-semibold">{t('لم يعد هذا الرابط صالحًا للدفع.')}</p>
                                <p className="text-sm text-muted">{t('تواصلي مع النادي ليرسل لك رابطًا جديدًا.')}</p>
                            </div>
                        )}
                    </div>
                </div>
            </section>
        </SiteLayout>
    );
}
