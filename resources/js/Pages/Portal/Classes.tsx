import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { CalendarCheck, Info, X } from 'lucide-react';
import PortalLayout, { rich } from '@/Layouts/PortalLayout';
import type { SiteInfo } from '@/Layouts/SiteLayout';
import { Badge, Button, Modal } from '@/Components/ui';
import { dayName, time } from '@/lib/format';
import { useT } from '@/lib/i18n';
import { bookingStatus, label } from '@/lib/labels';
import { DayChips, groupByDay, SessionLine, type SessionData } from '../Site/Schedule';
import type { MembershipData } from './Dashboard';

/**
 * A class with what she may do with it (from the server, by the club's clock): booking opens at 06:00 on its day
 * (`opens_at`, `is_open`) and closes when it starts (`started`); one class a day (`day_taken`: she has another that day).
 */
type PortalSession = SessionData & { booking_id: number | null; opens_at: string; is_open: boolean; started: boolean; day_taken: boolean };

interface Props {
    site: SiteInfo;
    seo: { title: string };
    sessions: PortalSession[];
    membership: MembershipData | null;
    cutoffHours: number;
    /** Her bookings on classes that have not ended (a class that has ended leaves the list; its record stays). */
    bookings: { id: number; status: string; session_id: number; program: string | null; trainer: string | null; starts_at: string }[];
}

export default function Classes({ site, seo, sessions, membership, cutoffHours, bookings }: Props) {
    const t = useT();
    const days = useMemo(() => groupByDay(sessions), [sessions]);
    const [active, setActive] = useState(days[0]?.[0] ?? '');
    const [busy, setBusy] = useState<number | null>(null);
    const [cancelling, setCancelling] = useState<PortalSession | null>(null);
    const current = days.find(([d]) => d === active)?.[1] ?? [];

    const book = (s: PortalSession) => {
        setBusy(s.id);
        router.post(route('portal.classes.book', { session: s.id }), {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    const cancel = () => {
        if (!cancelling?.booking_id) return;
        setBusy(cancelling.id);
        router.post(route('portal.bookings.cancel', { booking: cancelling.booking_id }), {}, {
            preserveScroll: true,
            onFinish: () => {
                setBusy(null);
                setCancelling(null);
            },
        });
    };

    // She cancels until the class starts; the class comes back to her plan before the cutoff only (the server decides both).
    const canCancel = (s: PortalSession) => !s.started;
    const refunds = (s: PortalSession) => new Date(s.starts_at.replace(' ', 'T')).getTime() - Date.now() > cutoffHours * 3600 * 1000;
    const muted = (text: string) => <span className="rounded-full border border-line px-4 py-2 text-xs text-muted">{text}</span>;

    return (
        <PortalLayout site={site} title={seo.title}>
            <div className="mb-6 grid gap-3 sm:grid-cols-2">
                <div className="rounded-2xl border border-line bg-white p-4 text-sm">
                    {membership && membership.books_classes === false ? (
                        // Bookings are refused on the server too (membership.gym_only); this says it before she tries.
                        <p className="text-amber-700">{t('باقتك الحالية لا تشمل حجز الحصص.')}</p>
                    ) : membership ? (
                        <p>
                            {rich(t('باقتك: :plan · الحصص المتبقية :left'), {
                                plan: <span className="font-medium">{membership.plan}</span>,
                                left: <span className="font-display text-base font-semibold text-brand num">{membership.sessions_left ?? '∞'}</span>,
                            })}
                        </p>
                    ) : (
                        <p className="text-amber-700">{t('لا يوجد اشتراك نشط حاليًا — الحجز يتطلب اشتراكًا ساريًا بتاريخ الحصة.')}</p>
                    )}
                </div>
                <div className="flex items-start gap-2 rounded-2xl bg-brand-50/70 p-4 text-sm text-brand-900">
                    <Info className="mt-0.5 size-4 shrink-0" />
                    <div className="space-y-1">
                        <p>{t('يُفتح حجز كل حصة الساعة 6 صباحًا من يومها، وحصة واحدة في اليوم. يمكنك الإلغاء حتى بدء الحصة ثم الحجز من جديد.')}</p>
                        {cutoffHours > 0 && (
                            <p>{rich(t('يمكنك إلغاء الحجز قبل الحصة بـ :hours ساعات على الأقل لاستعادة الحصة.', { unit: cutoffHours === 1 ? 'hour' : 'hours' }), { hours: <span className="num font-semibold">{cutoffHours}</span> })}</p>
                        )}
                    </div>
                </div>
            </div>

            {days.length === 0 ? (
                <p className="rounded-2xl border border-line bg-white p-10 text-center text-sm text-muted">{t('لا توجد حصص متاحة للحجز حاليًا.')}</p>
            ) : (
                <>
                    <DayChips days={days.map(([d]) => d)} value={active} onChange={setActive} />
                    <h2 className="mt-6 mb-3 font-display text-lg font-semibold">{dayName(active)}</h2>
                    <div className="space-y-3">
                        {current.map((s) => (
                            <SessionLine
                                key={s.id}
                                session={s}
                                action={
                                    s.booking_id ? (
                                        <span className="flex items-center gap-2">
                                            <Badge tone="green"><CalendarCheck className="size-3.5" /> {t('محجوزة')}</Badge>
                                            {canCancel(s) && (
                                                <button onClick={() => setCancelling(s)} className="grid size-8 place-items-center rounded-full border border-line text-muted hover:bg-red-50 hover:text-red-600" title={t('إلغاء الحجز')}>
                                                    <X className="size-4" />
                                                </button>
                                            )}
                                        </span>
                                    ) : membership?.books_classes === false ? (
                                        // No «Book» for a membership without classes (the server refuses it too, membership.gym_only).
                                        muted(t('غير مشمولة'))
                                    ) : s.started ? (
                                        muted(t('بدأت الحصة'))
                                    ) : s.is_full ? (
                                        muted(t('مكتملة'))
                                    ) : !s.is_open ? (
                                        // The server refuses it too (session.not_open): the time it opens, not a button.
                                        muted(t('يُفتح الحجز :time', { time: `${s.opens_at.slice(0, 10) === s.date ? '' : `${dayName(s.opens_at)} `}${time(s.opens_at)}` }))
                                    ) : s.day_taken ? (
                                        // One class a day (booking.daily_limit).
                                        muted(t('لديك حصة في هذا اليوم'))
                                    ) : (
                                        <Button size="sm" className="rounded-full" loading={busy === s.id} onClick={() => book(s)}>{t('احجزي')}</Button>
                                    )
                                }
                            />
                        ))}
                    </div>
                </>
            )}

            {bookings.length > 0 && (
                <section className="mt-10">
                    <h2 className="mb-3 font-display text-lg font-semibold">{t('حجوزاتي')}</h2>
                    <ul className="divide-y divide-line rounded-2xl border border-line bg-white">
                        {bookings.map((b) => {
                            const [statusLabel, tone] = label(bookingStatus, b.status);
                            return (
                                <li key={b.id} className="flex items-center justify-between gap-3 px-4 py-3 text-sm">
                                    <span>
                                        <span className="font-medium">{b.program}</span>
                                        <span className="text-muted"> · {dayName(b.starts_at)} {time(b.starts_at)}</span>
                                        {b.trainer && <span className="block text-xs text-muted">{b.trainer}</span>}
                                    </span>
                                    <Badge tone={tone}>{t(statusLabel)}</Badge>
                                </li>
                            );
                        })}
                    </ul>
                </section>
            )}

            <Modal
                open={cancelling !== null}
                onClose={() => setCancelling(null)}
                title={t('إلغاء الحجز')} size="compact"
                footer={
                    <>
                        <Button variant="outline" onClick={() => setCancelling(null)}>{t('تراجع')}</Button>
                        <Button variant="danger" loading={busy !== null} onClick={cancel}>{t('إلغاء الحجز')}</Button>
                    </>
                }
            >
                {cancelling && (refunds(cancelling) || membership?.sessions_left == null ? (
                    <p className="text-sm text-muted">
                        {rich(t('هل تريد إلغاء حجز :program يوم :day الساعة :time؟ ستُعاد الحصة إلى رصيدك.'), {
                            program: <span className="font-medium text-ink">{cancelling.program}</span>,
                            day: dayName(cancelling.date),
                            time: time(cancelling.time),
                        })}
                    </p>
                ) : (
                    // After the cutoff the seat is freed but the class stays counted on her plan (the server does the same).
                    <p className="text-sm text-muted">
                        {rich(t('هل تريد إلغاء حجز :program يوم :day الساعة :time؟ فات وقت استعادة الحصة، فلن تُعاد إلى رصيدك.'), {
                            program: <span className="font-medium text-ink">{cancelling.program}</span>,
                            day: dayName(cancelling.date),
                            time: time(cancelling.time),
                        })}
                    </p>
                ))}
            </Modal>
        </PortalLayout>
    );
}
