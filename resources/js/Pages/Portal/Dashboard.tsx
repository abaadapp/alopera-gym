import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import QRCode from 'react-qr-code';
import { CalendarCheck, CalendarClock, CreditCard, Dumbbell, FileText, Footprints, QrCode, RefreshCw, Snowflake, UserRound } from 'lucide-react';
import PortalLayout, { rich } from '@/Layouts/PortalLayout';
import type { SiteInfo } from '@/Layouts/SiteLayout';
import { Badge } from '@/Components/ui';
import { useCurrency } from '@/hooks/useShared';
import { cn } from '@/lib/cn';
import { date, dayName, money, number, time, dayCount } from '@/lib/format';
import { useT } from '@/lib/i18n';
import { label, membershipStatus } from '@/lib/labels';
import type { SessionData } from '../Site/Schedule';

export interface MembershipData {
    id: number;
    /** What this period gives, as it was sold (GymPresenter::membership). */
    opens_door_any_day?: boolean;
    books_classes?: boolean;
    plan: string;
    plan_id: number;
    kind: string;
    status: string;
    starts_on: string;
    ends_on: string;
    days_left: number;
    sessions_total: number | null;
    sessions_used: number;
    sessions_left: number | null;
    total: string;
    discount: string;
    credit_applied: string;
    freeze_days_used: number;
    freezes_count: number;
    freeze_allowed: boolean;
    max_freeze_days: number;
    invoice_id: number | null;
    cancel_reason: string | null;
    activated_at: string | null;
    created_at: string | null;
}

interface Props {
    site: SiteInfo;
    seo: { title: string };
    profile: { full_name: string; member_no: string; phone: string; email: string | null; qr_token: string | null; photo_url: string | null };
    current: MembershipData | null;
    next: MembershipData | null;
    /** With no membership: her paid training package, which counts as one. */
    training: { plan: string; ends_on: string | null; sessions_left: number } | null;
    upcoming: { id: number; session: SessionData }[];
    /** A membership bought online whose payment did not go through: nothing is sold until it is paid. */
    checkout: { plan: string | null; amount: string; currency: string } | null;
    openInvoices: { id: number; number: string; total: string; balance: string; issue_date: string }[];
    visits: number;
    onlinePayments: boolean;
}

/** The membership "card": status, expiry, days and sessions left, with a progress ring of the period. */
export function MembershipCard({ membership, compact = false }: { membership: MembershipData; compact?: boolean }) {
    const t = useT();
    const [statusLabel, tone] = label(membershipStatus, membership.status);
    const total = Math.max(1, Math.round((new Date(membership.ends_on).getTime() - new Date(membership.starts_on).getTime()) / 86400000) + 1);
    const pct = Math.min(100, Math.max(0, Math.round((membership.days_left / total) * 100)));
    const warn = membership.status === 'active' && membership.days_left <= 7;

    return (
        <div className={cn('relative overflow-hidden rounded-[2rem] bg-gradient-to-br from-brand to-brand-900 text-white shadow-xl shadow-brand/20', compact ? 'p-5' : 'p-6 sm:p-8')}>
            <div className="pointer-events-none absolute -top-16 -end-16 size-56 rounded-full bg-white/10" />
            <div className="pointer-events-none absolute -bottom-20 -start-10 size-48 rounded-full bg-white/5" />
            <div className="relative flex items-start justify-between gap-4">
                <div>
                    <p className="text-sm text-white/75">{t('اشتراكي')}</p>
                    <p className="mt-1 font-display text-2xl font-semibold">{membership.plan}</p>
                </div>
                <Badge tone={tone} className="bg-white/95">{t(statusLabel)}</Badge>
            </div>
            <div className="relative mt-6 grid grid-cols-3 gap-3">
                <div className="rounded-2xl bg-white/10 p-3">
                    <p className="text-xs text-white/70">{t('تنتهي في')}</p>
                    <p className="mt-1 text-sm font-semibold">{date(membership.ends_on)}</p>
                </div>
                <div className="rounded-2xl bg-white/10 p-3">
                    <p className="text-xs text-white/70">{t('الأيام المتبقية')}</p>
                    <p className="mt-1 font-display text-xl font-semibold num">{membership.days_left}</p>
                </div>
                <div className="rounded-2xl bg-white/10 p-3">
                    <p className="text-xs text-white/70">{t('الحصص المتبقية')}</p>
                    {/* What this period was sold with: a plan without classes shows none, not «∞». */}
                    {membership.books_classes === false
                        ? <p className="mt-1 text-sm font-semibold">{t('غير مشمولة')}</p>
                        : <p className="mt-1 font-display text-xl font-semibold num">{membership.sessions_left ?? '∞'}</p>}
                </div>
            </div>
            {membership.books_classes === false && (
                <p className="relative mt-4 text-xs text-white/80">{t('باقتك الحالية لا تشمل حجز الحصص.')}</p>
            )}
            {membership.books_classes !== false && membership.opens_door_any_day === false && (
                <p className="relative mt-4 text-xs text-white/80">{t('الدخول إلى النادي يوم الحصة المحجوزة فقط')}</p>
            )}
            {membership.status === 'active' && (
                <div className="relative mt-5">
                    <div className="h-2 overflow-hidden rounded-full bg-white/15">
                        <div className={cn('h-full rounded-full', warn ? 'bg-amber-300' : 'bg-white')} style={{ width: `${pct}%` }} />
                    </div>
                    <p className="mt-2 text-xs text-white/75">{t('من :from إلى :to', { from: date(membership.starts_on), to: date(membership.ends_on) })}</p>
                </div>
            )}
            {membership.status === 'frozen' && (
                <p className="relative mt-5 flex items-center gap-2 rounded-2xl bg-white/10 p-3 text-sm"><Snowflake className="size-4" /> {t('الاشتراك مجمّد — يُمدَّد تاريخ الانتهاء بعدد أيام التجميد.')}</p>
            )}
        </div>
    );
}

export default function Dashboard({ site, seo, profile, current, next, training, upcoming, checkout, openInvoices, visits, onlinePayments }: Props) {
    const currency = useCurrency();
    const t = useT();
    const [paying, setPaying] = useState<number | null>(null);
    const expiringSoon = current?.status === 'active' && current.days_left <= 7 && !next;

    const pay = (id: number) => {
        setPaying(id);
        router.post(route('portal.invoices.pay', { invoice: id }), {}, { onFinish: () => setPaying(null) });
    };
    const payCheckout = () => {
        setPaying(0);
        router.post(route('portal.checkout.pay'), {}, { onFinish: () => setPaying(null) });
    };

    return (
        <PortalLayout site={site} title={seo.title}>
            <div className="grid gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    {current ? (
                        <MembershipCard membership={current} />
                    ) : training ? (
                        <div className="rounded-[2rem] border border-brand-200 bg-white p-8 text-center">
                            <Dumbbell className="mx-auto size-10 text-brand" />
                            <p className="mt-3 font-display text-lg font-semibold">{training.plan}</p>
                            <p className="mt-1 text-sm text-muted">{t('الجلسات المتبقية')}: <span className="num">{training.sessions_left}</span>{training.ends_on && <> · {date(training.ends_on)}</>}</p>
                        </div>
                    ) : (
                        <div className="rounded-[2rem] border border-dashed border-brand-200 bg-white p-8 text-center">
                            <Dumbbell className="mx-auto size-10 text-brand-300" />
                            <p className="mt-3 font-display text-lg font-semibold">{t('لا يوجد اشتراك نشط')}</p>
                            {/* Without online payment nothing is sold here: she subscribes at the desk (WEB-02), no button to a dead end. */}
                            <p className="mt-1 text-sm text-muted">{next?.status === 'pending' ? t('لديك اشتراك بانتظار الدفع.') : onlinePayments ? t('اختاري باقة وابدئي الآن.') : t('الدفع الإلكتروني غير متاح حاليًا: اشتركي أو جدّدي في الاستقبال.')}</p>
                            {onlinePayments && (
                                <Link href={route('portal.renew')} className="mt-5 inline-flex items-center gap-2 rounded-full bg-brand px-6 py-2.5 text-sm font-medium text-white hover:bg-brand-600">
                                    <RefreshCw className="size-4" /> {t('اشتركي / جدّدي')}
                                </Link>
                            )}
                        </div>
                    )}

                    {expiringSoon && (
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4">
                            <p className="flex items-center gap-2 text-sm text-amber-800"><CalendarClock className="size-5 shrink-0" /><span>{rich(onlinePayments ? t('اشتراككِ ينتهي بعد :days. جدّديه الآن دون أن تفقدي أي يوم.') : t('اشتراككِ ينتهي بعد :days. جدّديه في الاستقبال دون أن تفقدي أي يوم.'), { days: <span className="num font-semibold">{dayCount(current?.days_left)}</span> })}</span></p>
                            {onlinePayments && <Link href={route('portal.renew')} className="rounded-full bg-amber-500 px-4 py-2 text-sm font-medium text-white hover:bg-amber-600">{t('جدّدي الآن')}</Link>}
                        </div>
                    )}

                    {next && (
                        <div className="rounded-2xl border border-line bg-white p-5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="font-medium">{next.status === 'pending' ? t('اشتراك بانتظار الدفع') : t('اشتراكك القادم')}</p>
                                <Badge tone={label(membershipStatus, next.status)[1]}>{t(label(membershipStatus, next.status)[0])}</Badge>
                            </div>
                            <p className="mt-2 text-sm text-muted">{next.plan} · {(next as { waiting?: boolean }).waiting ? t('يبدأ من أول زيارة لك للنادي.') : t('من :from إلى :to', { from: date(next.starts_on), to: date(next.ends_on) })}</p>
                            {next.status === 'pending' && <p className="mt-2 text-xs text-muted">{t('يُفعَّل تلقائيًا بعد تأكيد الدفع.')}</p>}
                        </div>
                    )}

                    {checkout && onlinePayments && (
                        <section className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-5">
                            <div>
                                <p className="font-medium text-amber-900">{t('اشتراك لم يكتمل دفعه')}{checkout.plan ? ` · ${checkout.plan}` : ''}</p>
                                <p className="mt-1 text-xs text-amber-800">{t('لم يُصدر اشتراككِ بعد: يُصدر ويُفعَّل فور تأكيد الدفع.')} <span className="num">{money(checkout.amount, checkout.currency)}</span></p>
                            </div>
                            <button onClick={payCheckout} disabled={paying === 0} className="rounded-full bg-brand px-4 py-2 text-xs font-medium text-white hover:bg-brand-600 disabled:opacity-60">
                                {paying === 0 ? t('جارٍ التحويل…') : t('أكملي الدفع')}
                            </button>
                        </section>
                    )}

                    {openInvoices.length > 0 && (
                        <section className="rounded-2xl border border-line bg-white p-5">
                            <h2 className="flex items-center gap-2 font-display text-lg font-semibold"><CreditCard className="size-5 text-brand" /> {t('فواتير مستحقة')}</h2>
                            <ul className="mt-4 divide-y divide-line">
                                {openInvoices.map((inv) => (
                                    <li key={inv.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                                        <div>
                                            <p className="text-sm font-medium num">{inv.number}</p>
                                            <p className="text-xs text-muted">{date(inv.issue_date)} · {rich(t('المتبقي :amount'), { amount: <span className="num">{money(inv.balance, currency)}</span> })}</p>
                                        </div>
                                        {onlinePayments ? (
                                            <button onClick={() => pay(inv.id)} disabled={paying === inv.id} className="rounded-full bg-brand px-4 py-2 text-xs font-medium text-white hover:bg-brand-600 disabled:opacity-60">
                                                {paying === inv.id ? t('جارٍ التحويل…') : t('ادفعي الآن')}
                                            </button>
                                        ) : (
                                            <span className="text-xs text-muted">{t('ادفعي في الاستقبال')}</span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    <section className="rounded-2xl border border-line bg-white p-5">
                        <div className="flex items-center justify-between">
                            <h2 className="flex items-center gap-2 font-display text-lg font-semibold"><CalendarCheck className="size-5 text-brand" /> {t('حصصي القادمة')}</h2>
                            {current?.books_classes !== false && <Link href={route('portal.classes')} className="text-sm text-brand">{t('احجزي حصة')}</Link>}
                        </div>
                        {upcoming.length === 0 ? (
                            <p className="py-6 text-center text-sm text-muted">{t('لا توجد حجوزات قادمة.')}</p>
                        ) : (
                            <ul className="mt-4 space-y-2">
                                {upcoming.map(({ id, session }) => (
                                    <li key={id} className="flex items-center gap-3 rounded-xl bg-brand-50/50 p-3">
                                        <span className="h-10 w-1 rounded-full" style={{ background: session.color ?? 'var(--brand)' }} />
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">{session.program}</p>
                                            <p className="text-xs text-muted">{dayName(session.date)} · {time(session.time)}{session.trainer ? ` · ${session.trainer}` : ''}</p>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </div>

                <aside className="space-y-6">
                    <div className="rounded-[2rem] border border-line bg-white p-6 text-center shadow-sm">
                        <p className="flex items-center justify-center gap-2 font-medium"><QrCode className="size-5 text-brand" /> {t('رمز الدخول')}</p>
                        {profile.qr_token ? (
                            <>
                                <div className="mx-auto mt-4 w-fit rounded-2xl border border-line bg-white p-4">
                                    <QRCode value={profile.qr_token} size={176} level="M" fgColor="#2a1f2d" title={t('رمز الدخول إلى النادي')} />
                                </div>
                                <p className="mt-3 text-xs text-muted">{t('اعرضي الرمز على قارئ الدخول أو في الاستقبال. يُسمح بالدخول تلقائيًا ما دام اشتراككِ ساريًا.')}</p>
                            </>
                        ) : (
                            <p className="mt-4 text-sm text-muted">{t('رمز الدخول غير متاح حاليًا. تواصلي مع الاستقبال.')}</p>
                        )}
                    </div>

                    <div className="rounded-2xl border border-line bg-white p-5">
                        <div className="flex items-center gap-3">
                            {profile.photo_url ? (
                                <img src={profile.photo_url} alt="" loading="lazy" decoding="async" width={48} height={48} className="size-12 rounded-full object-cover" />
                            ) : (
                                <span className="grid size-12 place-items-center rounded-full bg-brand-50 text-brand"><UserRound className="size-5" /></span>
                            )}
                            <div className="min-w-0">
                                <p className="truncate font-medium">{profile.full_name}</p>
                                <p className="text-xs text-muted">{rich(t('رقم المشتركة :number'), { number: <span className="num">{profile.member_no}</span> })}</p>
                            </div>
                        </div>
                        <div className="mt-4 flex items-center justify-between rounded-xl bg-brand-50/60 p-3 text-sm">
                            <span className="flex items-center gap-2 text-muted"><Footprints className="size-4 text-brand" /> {t('زياراتك آخر 30 يومًا')}</span>
                            <span className="font-display text-lg font-semibold num">{number(visits)}</span>
                        </div>
                        <div className="mt-3 grid grid-cols-2 gap-2 text-sm">
                            <Link href={route('portal.invoices')} className="flex items-center justify-center gap-1.5 rounded-xl border border-line py-2 hover:bg-brand-50"><FileText className="size-4" /> {t('الفواتير')}</Link>
                            <Link href={route('portal.renew')} className="flex items-center justify-center gap-1.5 rounded-xl border border-line py-2 hover:bg-brand-50"><RefreshCw className="size-4" /> {t('التجديد')}</Link>
                        </div>
                    </div>
                </aside>
            </div>
        </PortalLayout>
    );
}
