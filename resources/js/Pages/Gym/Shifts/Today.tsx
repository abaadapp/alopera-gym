import { Link } from '@inertiajs/react';
import { AlertTriangle, CalendarDays, ChevronLeft, ChevronRight, Coffee, Inbox } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, EmptyState, Notice, PageHeader } from '@/Components/ui';
import { dayName, time } from '@/lib/format';
import { span, stateLabel, stateTone, type Gap, type Person, type ShiftDef } from '@/lib/shifts';
import { cn } from '@/lib/cn';

type TodayShift = ShiftDef & { uncovered: boolean; closed: string | null; people: Person[] };

type Props = {
    date: string;
    today: string;
    shifts: TodayShift[];
    gaps: Gap[];
    closed: { id: number; reason: string } | null;
    pending: number;
    can: { manage: boolean };
};

function shiftDate(date: string, by: number): string {
    const d = new Date(`${date}T00:00:00`);
    d.setDate(d.getDate() + by);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** «اليوم»: each shift of the day in time order, who is in it and how each reads from her punches, and the gaps. */
export default function ShiftsToday({ date, today, shifts, gaps, closed, pending, can }: Props) {
    // Shifts and gaps on one time line.
    const items: ({ kind: 'shift'; at: string; shift: TodayShift } | { kind: 'gap'; at: string; gap: Gap })[] = [
        ...shifts.map((s) => ({ kind: 'shift' as const, at: s.starts_at, shift: s })),
        ...gaps.map((g) => ({ kind: 'gap' as const, at: g.from, gap: g })),
    ].sort((a, b) => a.at.localeCompare(b.at) || (a.kind === 'gap' ? 1 : -1));

    return (
        <ClubLayout title="الدوام اليوم">
            <PageHeader
                title={date === today ? 'الدوام اليوم' : 'الدوام'}
                subtitle={dayName(date)}
                actions={
                    <>
                        {pending > 0 && <Button variant="outline" href={route('club.shifts.requests')} icon={<Inbox className="size-4" />}>طلبات معلقة: {pending}</Button>}
                        <div className="flex items-center gap-1">
                            <Button variant="outline" href={route('club.shifts.today', { date: shiftDate(date, -1) })} icon={<ChevronRight className="size-4" />} aria-label="اليوم السابق" />
                            {date !== today && <Button variant="outline" href={route('club.shifts.today')}>اليوم</Button>}
                            <Button variant="outline" href={route('club.shifts.today', { date: shiftDate(date, 1) })} icon={<ChevronLeft className="size-4" />} aria-label="اليوم التالي" />
                        </div>
                    </>
                }
            />

            {closed && <Notice tone="gray" className="mb-4">النادي مغلق في هذا اليوم: {closed.reason}</Notice>}

            {items.length === 0 ? (
                <Card>
                    <EmptyState
                        icon={<CalendarDays />}
                        title="لا دوام مسجل في هذا اليوم"
                        description={can.manage ? 'عرّفي الفترات وضعي الموظفات فيها من «الجدول».' : undefined}
                        action={can.manage ? <Button href={route('club.shifts.roster')}>فتح الجدول</Button> : undefined}
                    />
                </Card>
            ) : (
                <div className="space-y-3">
                    {items.map((item) =>
                        item.kind === 'gap' ? (
                            <Notice key={`gap-${item.gap.from}`} tone="amber" icon={<AlertTriangle />}>
                                فجوة غير مغطاة <span className="whitespace-nowrap">{span(item.gap.from, item.gap.to)}</span> — لا توجد فترة في هذا الوقت.
                            </Notice>
                        ) : (
                            <ShiftCard key={item.shift.id} shift={item.shift} />
                        ),
                    )}
                </div>
            )}

            {can.manage && items.length > 0 && (
                <p className="mt-4 text-xs text-muted">
                    لتغيير يوم أو التبديل بين موظفتين افتحي <Link href={route('club.shifts.roster', { date })} className="underline">الجدول</Link>.
                </p>
            )}
        </ClubLayout>
    );
}

function ShiftCard({ shift }: { shift: TodayShift }) {
    const isBreak = shift.kind === 'break';

    return (
        <Card padded={false} className={cn('overflow-hidden', isBreak && 'opacity-70')}>
            <div className="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
                <span className="size-2.5 shrink-0 rounded-full" style={{ background: shift.color ?? '#9ca3af' }} />
                <span className="font-semibold">{shift.name}</span>
                <span className="whitespace-nowrap text-sm text-muted">{span(shift.starts_at, shift.ends_at)}</span>
                <span className="flex-1" />
                {isBreak && <Badge tone="gray"><Coffee />استراحة</Badge>}
                {shift.closed && <Badge tone="gray">ملغاة لهذا اليوم: {shift.closed}</Badge>}
                {shift.uncovered && !shift.closed && <Badge tone="red">غير مغطاة</Badge>}
            </div>
            {!isBreak && (
                <ul className="divide-y divide-line">
                    {shift.people.length === 0 && <li className="px-4 py-3 text-sm text-muted">لا أحد في هذه الفترة.</li>}
                    {shift.people.map((p) => (
                        <li key={p.day_id} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3">
                            <span className="min-w-24 font-medium">{p.employee}</span>
                            <Badge tone={stateTone(p)}>{stateLabel(p)}</Badge>
                            {(p.in || p.out) && (
                                <span className="text-xs text-muted">
                                    {p.in && <>دخلت <bdi>{time(p.in)}</bdi></>}
                                    {p.out && <> · خرجت <bdi>{time(p.out)}</bdi></>}
                                </span>
                            )}
                            {(p.starts_at !== shift.starts_at || p.ends_at !== shift.ends_at) && (
                                <span className="text-xs text-muted">دوامها اليوم <span className="whitespace-nowrap">{span(p.starts_at, p.ends_at)}</span></span>
                            )}
                            {p.note && <span className="text-xs text-muted">({p.note})</span>}
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}
