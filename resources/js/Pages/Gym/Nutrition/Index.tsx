import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Apple, CalendarClock, ChevronLeft, Link2Off, Loader2, Phone, UserPlus } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import SessionActions from '@/Components/Gym/Nutrition/SessionActions';
import { Badge, Button, Card, CardHeader, EmptyState, PageHeader, Pagination, SearchInput, Tabs } from '@/Components/ui';
import { useCan } from '@/hooks/useShared';
import { date, dayName, phone as fmtPhone, time } from '@/lib/format';
import type { Paginated } from '@/types';

export type NutritionRow = {
    id: number;
    member: { name: string; phone: string | null; member_no: string | null } | null;
    package: string | null;
    trainer: string | null;
    starts_on: string | null;
    expires_on: string | null;
    status: string;
    sessions_total: number;
    sessions_used: number;
    remaining: number;
};

export const NUTRITION_STATUS: Record<string, [string, 'green' | 'amber' | 'gray' | 'red']> = {
    active: ['نشط', 'green'],
    pending: ['بانتظار الدفع', 'amber'],
    completed: ['مكتمل', 'gray'],
    expired: ['منتهٍ', 'gray'],
    cancelled: ['ملغى', 'red'],
};

const TABS = ['active', 'pending', 'completed', 'expired', 'all'] as const;
type Tab = (typeof TABS)[number];

/** True while Inertia is fetching the next page of this screen (a tab, a search, a page number). */
function useNavigating(): boolean {
    const [busy, setBusy] = useState(false);
    useEffect(() => {
        const off = [router.on('start', () => setBusy(true)), router.on('finish', () => setBusy(false))];
        return () => off.forEach((f) => f());
    }, []);
    return busy;
}

/**
 * «مشتركات التغذية»: the nutritionist's list of the nutrition packages' subscribers — hers only, unless she may see all
 * (the server scopes the query; nothing else of the member, and no money, is sent).
 */
export type Appointment = { id: number; subscription_id: number; member: string | null; phone: string | null; starts_at: string; ends_at: string; status: string; started: boolean };

export default function NutritionIndex({ subscriptions, counts, filters, all, linked, appointments, today }: {
    appointments: Appointment[];
    today: string;
    subscriptions: Paginated<NutritionRow>;
    counts: Record<string, number>;
    filters: { status: string; q: string };
    all: boolean;
    linked: boolean;
}) {
    const busy = useNavigating();
    const can = useCan();
    const total = Object.values(counts).reduce((a, b) => a + Number(b), 0);
    const tabs = TABS.map((key) => ({ key, label: key === 'all' ? 'الكل' : NUTRITION_STATUS[key][0], count: key === 'all' ? total : Number(counts[key] ?? 0) }));

    return (
        <ClubLayout title="مشتركات التغذية">
            <PageHeader
                title="مشتركات التغذية"
                subtitle={all ? 'كل المشتركات في باقات التغذية' : 'المشتركات في باقات التغذية المسندة إليكِ'}
                actions={
                    <>
                        <SearchInput value={filters.q} placeholder="ابحثي بالاسم أو الهاتف" extra={{ status: filters.status }} />
                        {/* A new client registered here (the members' own form), then sold her nutrition package from her profile. */}
                        {can('members.manage') && <Button href={route('club.members.create')} icon={<UserPlus className="size-4" />}>تسجيل مشتركة</Button>}
                    </>
                }
            />

            {!linked ? (
                <Card>
                    <EmptyState icon={<Link2Off className="size-6" />} title="حسابك غير مرتبط بملف أخصائية" description="اطلبي من الإدارة ربط حسابك بملفك في فريق التدريب لتظهر مشتركاتك هنا." />
                </Card>
            ) : (
                <>
                    {appointments.length > 0 && <Appointments rows={appointments} today={today} />}
                    <Card padded={false}>
                        <div className="overflow-x-auto px-4 pt-3">
                            <Tabs<Tab>
                                tabs={tabs}
                                value={(TABS as readonly string[]).includes(filters.status) ? (filters.status as Tab) : 'active'}
                                onChange={(key) => router.get(route('club.nutrition.index'), { status: key, q: filters.q || undefined }, { preserveState: true, replace: true })}
                                className="border-0"
                                trailing={busy ? <Loader2 className="size-4 animate-spin text-muted" aria-label="جارٍ التحميل" /> : undefined}
                            />
                        </div>

                        <div className={busy ? 'opacity-60 transition-opacity' : 'transition-opacity'} aria-busy={busy}>
                            {subscriptions.data.length === 0 ? (
                                <EmptyState
                                    icon={<Apple className="size-6" />}
                                    title={filters.q ? 'لا نتائج للبحث' : 'لا توجد مشتركات'}
                                    description={filters.q ? 'جرّبي اسمًا آخر أو رقم هاتف.' : 'تظهر هنا المشتركات في باقات التغذية بعد بيعها وإسنادها إليكِ.'}
                                />
                            ) : (
                                <ul className="divide-y divide-line">
                                    {subscriptions.data.map((s) => {
                                        const [label, tone] = NUTRITION_STATUS[s.status] ?? [s.status, 'gray'];
                                        return (
                                            <li key={s.id}>
                                                <Link href={route('club.nutrition.show', s.id)} className={s.status === 'cancelled' && !all ? 'pointer-events-none flex items-center gap-3 px-4 py-3 opacity-60' : 'flex items-center gap-3 px-4 py-3 hover:bg-canvas'}>
                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            <p className="truncate font-medium text-ink">{s.member?.name ?? '—'}</p>
                                                            <Badge tone={tone}>{label}</Badge>
                                                        </div>
                                                        <p className="mt-0.5 text-sm text-muted">{s.package ?? '—'}{all && s.trainer ? ` · ${s.trainer}` : ''}</p>
                                                        <p className="mt-0.5 text-xs text-muted">
                                                            من <span className="num">{date(s.starts_on)}</span> إلى <span className="num">{date(s.expires_on)}</span>
                                                            {s.member?.phone && <> · <Phone className="inline size-3" /> <span className="num" dir="ltr">{fmtPhone(s.member.phone)}</span></>}
                                                        </p>
                                                    </div>
                                                    <div className="shrink-0 text-center">
                                                        <p className="text-lg font-semibold text-ink num">{s.remaining}</p>
                                                        <p className="text-[11px] text-muted">متابعة متبقية</p>
                                                    </div>
                                                    <ChevronLeft className="size-4 shrink-0 text-[#d1d5db]" />
                                                </Link>
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </div>
                        <Pagination data={subscriptions} />
                    </Card>
                </>
            )}
        </ClubLayout>
    );
}

/**
 * «مواعيدي»: her follow-ups not yet closed — the ones whose time has come first, with «ابدئي الجلسة / غاب», then the coming
 * week. Each opens the subscriber's page.
 */
function Appointments({ rows, today }: { rows: Appointment[]; today: string }) {
    const due = rows.filter((a) => a.started);
    return (
        <Card className="mb-4">
            <CardHeader title="مواعيدي" subtitle={due.length > 0 ? `${due.length} بانتظار الإنهاء` : 'جلسات المتابعة في الأيام السبعة القادمة'} />
            <ul className="space-y-2">
                {rows.map((a) => {
                    const day = a.starts_at.slice(0, 10);
                    return (
                        <li key={a.id} className={a.started ? 'rounded-[12px] border border-amber-200 bg-amber-50/50 p-3' : 'rounded-[12px] border border-line p-3'}>
                            <div className="flex items-start justify-between gap-2">
                                <Link href={route('club.nutrition.show', a.subscription_id)} className="min-w-0">
                                    <p className="truncate text-sm font-medium text-ink">{a.member ?? '—'}</p>
                                    <p className="text-xs text-muted">
                                        <CalendarClock className="me-1 inline size-3.5" />
                                        {day === today ? 'اليوم' : dayName(day)} · {time(a.starts_at)}
                                    </p>
                                </Link>
                                {a.phone && <a href={`tel:+${a.phone}`} className="shrink-0 text-xs text-muted num" dir="ltr"><Phone className="me-0.5 inline size-3.5" />{fmtPhone(a.phone)}</a>}
                            </div>
                            {a.started && (
                                <div className="mt-2 flex gap-1.5">
                                    <SessionActions id={a.id} started />
                                </div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}
