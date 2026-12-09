import { useState } from 'react';
import { router } from '@inertiajs/react';
import { AlertTriangle, ArrowLeftRight, CalendarOff, CalendarRange, ChevronLeft, ChevronRight, Clock, Repeat, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, EmptyState, Notice, PageHeader } from '@/Components/ui';
import DayCellPanel from '@/Components/Gym/Shifts/DayCellPanel';
import PatternEditor from '@/Components/Gym/Shifts/PatternEditor';
import ShiftDefinitions from '@/Components/Gym/Shifts/ShiftDefinitions';
import CloseDayDialog from '@/Components/Gym/Shifts/CloseDayDialog';
import { MONTHS, WEEKDAYS, date as fullDate } from '@/lib/format';
import { span, WEEK_ORDER, type Gap, type Person, type ShiftDef } from '@/lib/shifts';
import { cn } from '@/lib/cn';

type Employee = { id: number; name: string; status: string; has_account: boolean };
type Closure = { id: number; date: string; shift_id: number | null; reason: string };

type Props = {
    view: 'week' | 'month';
    date: string;
    from: string;
    to: string;
    today: string;
    dates: string[];
    shifts: ShiftDef[];
    cells: Record<string, Person[]>;
    uncovered: Record<string, { shifts: number[]; gaps: Gap[] }>;
    closures: Closure[];
    pattern: Record<string, number[]>;
    employees: Employee[];
    can: { manage: boolean };
};

function addDays(iso: string, by: number): string {
    const d = new Date(`${iso}T00:00:00`);
    d.setDate(d.getDate() + by);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function addMonths(iso: string, by: number): string {
    const d = new Date(`${iso}T00:00:00`);
    d.setDate(1);
    d.setMonth(d.getMonth() + by);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`;
}

const weekday = (iso: string) => new Date(`${iso}T00:00:00`).getDay();
const dayNum = (iso: string) => Number(iso.slice(8, 10));

/** «الجدول»: the roster as a week (shifts × days) or a month; management changes a day, swaps two cells, edits the weekly roster. */
export default function ShiftsRoster(props: Props) {
    const { view, date, from, to, today, dates, shifts, cells, uncovered, closures, pattern, employees, can } = props;
    const [cell, setCell] = useState<{ date: string; shiftId: number } | null>(null);
    const [swapFrom, setSwapFrom] = useState<Person | null>(null);
    const [dialog, setDialog] = useState<'shifts' | 'pattern' | 'close' | null>(null);
    const rows = shifts.filter((s) => !s.archived);
    const closureFor = (d: string, shiftId: number) => closures.find((c) => c.date === d && (c.shift_id === null || c.shift_id === shiftId)) ?? null;
    const go = (params: Record<string, string>) => router.get(route('club.shifts.roster'), { view, date, ...params }, { preserveScroll: true });

    const pick = (p: Person) => {
        if (!swapFrom) return;
        if (p.day_id !== swapFrom.day_id) router.post(route('club.shifts.days.swap'), { a: swapFrom.day_id, b: p.day_id }, { preserveScroll: true, onFinish: () => setSwapFrom(null) });
    };

    const title = view === 'week' ? `${fullDate(from)} – ${fullDate(to)}` : `${MONTHS[Number(date.slice(5, 7)) - 1]} ${date.slice(0, 4)}`;
    const shiftOfCell = cell ? shifts.find((s) => s.id === cell.shiftId) : null;

    return (
        <ClubLayout title="جدول الدوام">
            <PageHeader
                title="جدول الدوام"
                subtitle={title}
                actions={
                    <>
                        <div className="flex items-center gap-1">
                            <Button variant="outline" icon={<ChevronRight className="size-4" />} aria-label="السابق" onClick={() => go({ date: view === 'week' ? addDays(from, -7) : addMonths(date, -1) })} />
                            <Button variant="outline" onClick={() => go({ date: today })}>الآن</Button>
                            <Button variant="outline" icon={<ChevronLeft className="size-4" />} aria-label="التالي" onClick={() => go({ date: view === 'week' ? addDays(from, 7) : addMonths(date, 1) })} />
                        </div>
                        <Button variant="outline" icon={<CalendarRange className="size-4" />} onClick={() => go({ view: view === 'week' ? 'month' : 'week' })}>{view === 'week' ? 'الشهر' : 'الأسبوع'}</Button>
                        {can.manage && (
                            <>
                                <Button variant="outline" icon={<Clock className="size-4" />} onClick={() => setDialog('shifts')}>الفترات</Button>
                                <Button variant="outline" icon={<Repeat className="size-4" />} onClick={() => setDialog('pattern')}>الجدول الثابت</Button>
                                <Button variant="outline" icon={<CalendarOff className="size-4" />} onClick={() => setDialog('close')}>إغلاق يوم</Button>
                            </>
                        )}
                    </>
                }
            />

            {swapFrom && (
                <Notice tone="blue" icon={<ArrowLeftRight />} className="mb-4">
                    تبديل {swapFrom.employee}: اضغطي على الموظفة الأخرى في الجدول.
                    <Button size="sm" variant="ghost" className="ms-2" icon={<X className="size-4" />} onClick={() => setSwapFrom(null)}>إلغاء</Button>
                </Notice>
            )}

            {rows.length === 0 ? (
                <Card>
                    <EmptyState icon={<Clock />} title="لا توجد فترات بعد" description="ابدئي بتعريف الفترات وأوقاتها، ثم ضعي الموظفات في الجدول الثابت."
                        action={can.manage ? <Button onClick={() => setDialog('shifts')}>أضف أول فترة</Button> : undefined} />
                </Card>
            ) : view === 'week' ? (
                <Card padded={false} className="overflow-x-auto">
                    <table className="w-full min-w-[760px] border-collapse text-sm">
                        <thead>
                            <tr className="border-b border-line">
                                <th className="sticky start-0 z-10 w-36 bg-white px-3 py-2 text-start font-medium text-muted">الفترة</th>
                                {dates.map((d) => (
                                    <th key={d} className={cn('px-2 py-2 text-center font-medium', d === today ? 'text-brand' : 'text-muted')}>
                                        <div>{WEEKDAYS[weekday(d)]}</div>
                                        <div className="num text-xs">{dayNum(d)}</div>
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((s) => (
                                <tr key={s.id} className={cn('border-b border-line align-top', s.kind === 'break' && 'bg-[#fafafa] text-muted')}>
                                    <th className={cn('sticky start-0 z-10 px-3 py-2 text-start font-normal', s.kind === 'break' ? 'bg-[#fafafa]' : 'bg-white')}>
                                        <div className="flex items-center gap-2 font-medium"><span className="size-2.5 rounded-full" style={{ background: s.color ?? '#9ca3af' }} />{s.name}</div>
                                        <div className="whitespace-nowrap text-xs text-muted">{span(s.starts_at, s.ends_at)}</div>
                                    </th>
                                    {dates.map((d) => {
                                        if (s.kind === 'break') return <td key={d} className="px-2 py-2 text-center text-xs">استراحة</td>;
                                        const people = cells[`${d}|${s.id}`] ?? [];
                                        const closed = closureFor(d, s.id);
                                        const missing = (uncovered[d]?.shifts ?? []).includes(s.id);
                                        return (
                                            <td key={d} className={cn('px-1.5 py-1.5', d === today && 'bg-brand-50/40')}>
                                                <div
                                                    role={can.manage && !swapFrom ? 'button' : undefined}
                                                    tabIndex={can.manage && !swapFrom ? 0 : undefined}
                                                    onClick={() => can.manage && !swapFrom && setCell({ date: d, shiftId: s.id })}
                                                    onKeyDown={(e) => e.key === 'Enter' && can.manage && !swapFrom && setCell({ date: d, shiftId: s.id })}
                                                    className={cn('flex min-h-14 flex-col gap-1 rounded-lg p-1.5', can.manage && !swapFrom && 'cursor-pointer hover:bg-brand-50', missing && !closed && 'bg-red-50')}
                                                >
                                                    {closed && <span className="text-xs text-muted">مغلق</span>}
                                                    {!closed && missing && people.length === 0 && <span className="text-xs font-medium text-red-700">غير مغطاة</span>}
                                                    {people.map((p) => (
                                                        <button
                                                            key={p.day_id}
                                                            type="button"
                                                            disabled={!swapFrom}
                                                            onClick={(e) => { e.stopPropagation(); pick(p); }}
                                                            className={cn(
                                                                'flex items-center gap-1 truncate rounded-md px-1.5 py-0.5 text-start text-xs',
                                                                p.status === 'leave' ? 'bg-violet-50 text-violet-700 line-through' : 'bg-white ring-1 ring-line',
                                                                swapFrom && 'cursor-pointer hover:ring-brand',
                                                                swapFrom?.day_id === p.day_id && 'ring-2 ring-brand',
                                                                closed && 'opacity-50',
                                                            )}
                                                            title={p.note ?? undefined}
                                                        >
                                                            {p.changed && <span className="size-1.5 shrink-0 rounded-full bg-amber-500" aria-label="تغيير عن الجدول" />}
                                                            {p.employee}
                                                        </button>
                                                    ))}
                                                </div>
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                            {dates.some((d) => (uncovered[d]?.gaps ?? []).length > 0) && (
                                <tr>
                                    <th className="px-3 py-2 text-start text-xs font-medium text-amber-700"><AlertTriangle className="inline size-3.5" /> فجوات</th>
                                    {dates.map((d) => (
                                        <td key={d} className="px-2 py-2 text-center text-xs text-amber-700">
                                            {(uncovered[d]?.gaps ?? []).map((g) => <div key={g.from} className="whitespace-nowrap">{span(g.from, g.to)}</div>)}
                                        </td>
                                    ))}
                                </tr>
                            )}
                        </tbody>
                    </table>
                    <p className="px-3 py-2 text-xs text-muted">
                        <span className="me-1 inline-block size-1.5 rounded-full bg-amber-500 align-middle" /> تغيير عن الجدول الثابت · {can.manage ? 'اضغطي على خانة لتغييرها.' : ''}
                    </p>
                </Card>
            ) : (
                <MonthGrid dates={dates} today={today} shifts={rows} cells={cells} uncovered={uncovered} closures={closures} onOpen={(d) => go({ view: 'week', date: d })} />
            )}

            {cell && shiftOfCell && (
                <DayCellPanel
                    date={cell.date}
                    today={today}
                    shift={shiftOfCell}
                    people={cells[`${cell.date}|${cell.shiftId}`] ?? []}
                    employees={employees}
                    closure={closureFor(cell.date, cell.shiftId)}
                    onSwap={(p) => { setCell(null); setSwapFrom(p); }}
                    onClose={() => setCell(null)}
                />
            )}
            {dialog === 'shifts' && <ShiftDefinitions shifts={shifts} onClose={() => setDialog(null)} />}
            {dialog === 'pattern' && <PatternEditor shifts={shifts} employees={employees} pattern={pattern} tomorrow={addDays(today, 1)} onClose={() => setDialog(null)} />}
            {dialog === 'close' && <CloseDayDialog date={date < today ? today : date} shifts={shifts} onClose={() => setDialog(null)} />}
        </ClubLayout>
    );
}

function MonthGrid({ dates, today, shifts, cells, uncovered, closures, onOpen }: { dates: string[]; today: string; shifts: ShiftDef[]; cells: Record<string, Person[]>; uncovered: Props['uncovered']; closures: Closure[]; onOpen: (d: string) => void }) {
    const lead = WEEK_ORDER.indexOf(weekday(dates[0]));
    const work = shifts.filter((s) => s.kind === 'work');

    return (
        <Card padded={false} className="overflow-x-auto">
            <div className="grid min-w-[700px] grid-cols-7 border-line">
                {WEEK_ORDER.map((d) => <div key={d} className="border-b border-line px-2 py-2 text-center text-xs font-medium text-muted">{WEEKDAYS[d]}</div>)}
                {Array.from({ length: lead }).map((_, i) => <div key={`lead-${i}`} className="border-b border-e border-line" />)}
                {dates.map((d) => {
                    const closed = closures.some((c) => c.date === d && c.shift_id === null);
                    const missing = (uncovered[d]?.shifts ?? []).length > 0;
                    return (
                        <button key={d} type="button" onClick={() => onOpen(d)} className={cn('flex min-h-24 flex-col justify-start border-b border-e border-line p-1.5 text-start hover:bg-brand-50', d === today && 'bg-brand-50/40')}>
                            <div className="mb-1 flex items-center gap-1">
                                <span className={cn('num text-xs font-semibold', d === today && 'text-brand')}>{dayNum(d)}</span>
                                {missing && !closed && <span className="size-1.5 rounded-full bg-red-500" aria-label="فترة غير مغطاة" />}
                            </div>
                            {closed ? <Badge tone="gray">مغلق</Badge> : work.map((s) => {
                                const names = (cells[`${d}|${s.id}`] ?? []).filter((p) => p.status === 'work').map((p) => p.employee).join('، ');
                                return names ? <div key={s.id} className="truncate text-[11px] leading-5"><span className="text-muted">{s.name}:</span> {names}</div> : null;
                            })}
                        </button>
                    );
                })}
            </div>
        </Card>
    );
}
