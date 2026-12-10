import { useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { CalendarDays, ChevronLeft, Clock, Dumbbell, Link2Off, Phone, UserRound, Users } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import PtCloseActions from '@/Components/PtCloseActions';
import { Badge, Button, Card, CardHeader, EmptyState, ItemCard, PageHeader } from '@/Components/ui';
import { dayName, phone as fmtPhone, time, week } from '@/lib/format';
import { cn } from '@/lib/cn';
import { useCan } from '@/hooks/useShared';

type SessionItem = {
    id: number;
    program: string | null;
    color: string | null;
    starts_at: string;
    date: string;
    time: string;
    end_time: string;
    capacity: number;
    booked: number;
    is_full: boolean;
    room: string | null;
    status: string;
};

type PtItem = { id: number; member: string | null; phone: string | null; starts_at: string; date: string; time: string; ends_at: string; status: string; notes: string | null; started: boolean };

const PT_STATUS: Record<string, [string, 'blue' | 'green' | 'red' | 'gray']> = {
    scheduled: ['مجدولة', 'blue'],
    completed: ['تمت', 'green'],
    no_show: ['غاب', 'red'],
    cancelled: ['ملغاة', 'gray'],
};

const weekday = new Intl.DateTimeFormat('ar', { weekday: 'long', timeZone: 'UTC' });



function SessionCard({ s, today }: { s: SessionItem; today: string }) {
    return (
        <ItemCard
            href={route('club.trainer.session', s.id)}
            accent={s.color}
            title={s.program}
            meta={`${s.date === today ? '' : `${dayName(s.date)} · `}${time(s.time)} – ${time(s.end_time)}${s.room ? ` · ${s.room}` : ''}`}
            trailing={
                <span className="flex items-center gap-2">
                    <span className="text-end">
                        {s.status === 'completed' ? <Badge tone="green">منتهية</Badge> : s.is_full ? <Badge tone="red">مكتملة</Badge> : null}
                        <span className="mt-1 block text-sm"><Users className="me-1 inline size-3.5 text-muted" /><span className="num">{s.booked}/{s.capacity}</span></span>
                    </span>
                    <ChevronLeft className="size-4 text-[#d1d5db]" />
                </span>
            }
        />
    );
}

function PtCard({ p, showDay = false }: { p: PtItem; showDay?: boolean }) {
    const [label, tone] = PT_STATUS[p.status] ?? [p.status, 'gray'];
    return (
        <div className="rounded-[12px] border border-line bg-white p-3">
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="truncate text-sm font-medium"><UserRound className="me-1 inline size-4 text-muted" />{p.member ?? '—'}</p>
                    <p className="text-xs text-muted">جلسة فردية · {showDay ? `${dayName(p.date)} · ` : ''}{time(p.time)} – {time(p.ends_at)}</p>
                    {p.phone && <a href={`tel:+${p.phone}`} className="text-xs text-muted num" dir="ltr"><Phone className="me-0.5 inline size-3.5" />{fmtPhone(p.phone)}</a>}
                </div>
                <Badge tone={tone}>{label}</Badge>
            </div>
            {p.status === 'scheduled' && (
                <div className="mt-2 flex gap-1.5">
                    <PtCloseActions id={p.id} started={p.started} />
                </div>
            )}
        </div>
    );
}

/**
 * «جدولي»: the trainer's own screen. What she still has to finish comes first (classes and private sessions that have
 * started and are not closed); then her week from the system, a strip of seven days, each day's classes and private
 * sessions together in time order. The club's whole schedule is one tap away.
 */
export default function TrainerPanel({ trainer, today, sessions, pt, pending, recent }: {
    trainer: { id: number; name: string } | null;
    today: string;
    sessions: SessionItem[];
    pt: PtItem[];
    pending: { classes: SessionItem[]; pt: PtItem[] };
    recent: SessionItem[];
}) {
    const can = useCan();
    const days = week(today);
    const [day, setDay] = useState(today);
    const chips = useRef<(HTMLButtonElement | null)[]>([]);

    // Tabs pattern: arrows move between days (in RTL, ← is the next day), Home/End to the first and last.
    const onChipKey = (e: KeyboardEvent<HTMLButtonElement>, i: number) => {
        const next = { ArrowLeft: i + 1, ArrowRight: i - 1, Home: 0, End: days.length - 1 }[e.key];
        if (next === undefined) return;
        e.preventDefault();
        const j = (next + days.length) % days.length;
        setDay(days[j]);
        chips.current[j]?.focus();
    };

    if (!trainer) {
        return (
            <ClubLayout title="جدولي">
                <PageHeader title="جدولي" subtitle="حصص المدربة وجلساتها" />
                <Card>
                    <EmptyState icon={<Link2Off className="size-6" />} title="حسابك غير مرتبط بملف مدربة" description="اطلبي من الإدارة ربط حسابك بملفك في صفحة فريق التدريب لتظهر حصصك هنا." />
                </Card>
            </ClubLayout>
        );
    }

    type Entry = { at: string; key: string; node: ReactNode };
    const entriesOf = (d: string): Entry[] => [
        ...sessions.filter((s) => s.date === d).map((s) => ({ at: s.time, key: `c${s.id}`, node: <SessionCard s={s} today={d} /> })),
        ...pt.filter((p) => p.date === d).map((p) => ({ at: p.time, key: `p${p.id}`, node: <PtCard p={p} /> })),
    ].sort((a, b) => a.at.localeCompare(b.at));
    const count = (d: string) => sessions.filter((s) => s.date === d).length + pt.filter((p) => p.date === d).length;
    const entries = entriesOf(day);
    const waiting = pending.classes.length + pending.pt.length;

    return (
        <ClubLayout title="جدولي">
            <PageHeader
                title={`أهلًا ${trainer.name}`}
                subtitle={`اليوم ${count(today)} · هذا الأسبوع ${sessions.length + pt.length}${waiting > 0 ? ` · بانتظار الإنهاء ${waiting}` : ''}`}
                actions={
                    <>
                        {(can('training.files') || can('training.view_all')) && <Button variant="outline" href={route('club.training.index')} icon={<Dumbbell className="size-4" />}>ملفات التدريب</Button>}
                        <Button variant="outline" href={route('club.schedule.index')} icon={<CalendarDays className="size-4" />}>جدول النادي</Button>
                    </>
                }
            />

            <div className="grid gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    {waiting > 0 && (
                        <section>
                            <h2 className="mb-3 flex items-center gap-1.5 text-sm font-semibold text-amber-700"><Clock className="size-4" />بانتظار الإنهاء</h2>
                            <div className="space-y-2">
                                {pending.classes.map((s) => <SessionCard key={`c${s.id}`} s={s} today="" />)}
                                {pending.pt.map((p) => <PtCard key={`p${p.id}`} p={p} showDay />)}
                            </div>
                        </section>
                    )}

                    <section>
                        <h2 className="mb-3 text-sm font-semibold text-muted">جدولي</h2>
                        <div className="-mx-1 mb-3 flex gap-1.5 overflow-x-auto px-1 pb-1" role="tablist" aria-label="أيام الأسبوع">
                            {days.map((d, i) => {
                                const n = count(d);
                                const on = d === day;
                                return (
                                    <button
                                        key={d}
                                        type="button"
                                        ref={(el) => { chips.current[i] = el; }}
                                        role="tab"
                                        aria-selected={on}
                                        tabIndex={on ? 0 : -1}
                                        onClick={() => setDay(d)}
                                        onKeyDown={(e) => onChipKey(e, i)}
                                        className={cn(
                                            'flex min-w-[3.75rem] flex-1 shrink-0 flex-col items-center gap-0.5 rounded-xl border px-2 py-2 transition-colors',
                                            on ? 'border-brand bg-brand text-white' : 'border-line bg-white text-ink hover:bg-canvas',
                                        )}
                                    >
                                        <span className={cn('whitespace-nowrap text-[11px]', on ? 'text-white/85' : 'text-muted')}>{d === today ? 'اليوم' : weekday.format(new Date(`${d}T00:00:00Z`))}</span>
                                        <span className="num text-lg font-semibold leading-none">{Number(d.slice(8, 10))}</span>
                                        <span className={cn('num text-[11px]', n === 0 ? 'text-transparent' : on ? 'text-white/85' : 'text-brand')} aria-label={`${n} مواعيد`}>{n > 0 ? n : '·'}</span>
                                    </button>
                                );
                            })}
                        </div>
                        {entries.length === 0 ? (
                            <Card><p className="text-center text-sm text-muted">لا حصص ولا جلسات {day === today ? 'اليوم' : `يوم ${dayName(day)}`}.</p></Card>
                        ) : (
                            <div className="space-y-2">{entries.map((e) => <div key={e.key}>{e.node}</div>)}</div>
                        )}
                    </section>
                </div>

                {recent.length > 0 && (
                    <Card>
                        <CardHeader title="حصص انتهت" subtitle="لتصحيح الحضور إن لزم" />
                        <div className="space-y-2">{recent.map((s) => <SessionCard key={s.id} s={s} today="" />)}</div>
                    </Card>
                )}
            </div>
        </ClubLayout>
    );
}
