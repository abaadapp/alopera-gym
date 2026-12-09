import { useState } from 'react';
import { router } from '@inertiajs/react';
import { ArrowLeftRight, CalendarOff, Plus, RotateCcw, Trash2, UserRoundX } from 'lucide-react';
import { Badge, Button, Field, Input, Modal, Notice, Select } from '@/Components/ui';
import { dayName } from '@/lib/format';
import { span, type Person, type ShiftDef } from '@/lib/shifts';

type Employee = { id: number; name: string; status: string };
type Closure = { id: number; date: string; shift_id: number | null; reason: string };

type Props = {
    date: string;
    today: string;
    shift: ShiftDef;
    people: Person[];
    employees: Employee[];
    closure: Closure | null;
    onSwap: (p: Person) => void;
    onClose: () => void;
};

const opts = { preserveScroll: true, preserveState: true };

/** One cell of the roster (a shift on a date): who is in it, and what management changes there directly. */
export default function DayCellPanel({ date, today, shift, people, employees, closure, onSwap, onClose }: Props) {
    const past = date < today;
    const [reason, setReason] = useState('');
    const [adding, setAdding] = useState('');
    const [timesFor, setTimesFor] = useState<Person | null>(null);
    const [times, setTimes] = useState({ starts_at: shift.starts_at, ends_at: shift.ends_at });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const withReason = { reason: reason || null };
    const done = { ...opts, onError: (e: Record<string, string>) => setErrors(e), onSuccess: () => setErrors({}) };

    const change = (p: Person, data: Record<string, unknown>) => router.patch(route('club.shifts.days.update', p.day_id), { ...data, ...withReason }, done);
    const free = employees.filter((e) => !people.some((p) => p.employee_id === e.id && p.status === 'work'));

    return (
        <Modal open onClose={onClose} title={`${shift.name} — ${dayName(date)}`} description={<span className="whitespace-nowrap">{span(shift.starts_at, shift.ends_at)}</span>}>
            <div className="space-y-4">
                {past && (
                    <Field label="سبب التغيير" required error={errors.reason} hint="هذا يوم مضى: أي تغيير فيه يحتاج سببًا ويبقى في السجل.">
                        <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="مثل: مرضت ولم تبلّغ" />
                    </Field>
                )}
                {(errors.ends_at || errors.status || errors.b) && <Notice tone="red">{errors.ends_at ?? errors.status ?? errors.b}</Notice>}

                {closure ? (
                    <Notice tone="gray">
                        {closure.shift_id ? 'الفترة ملغاة في هذا اليوم' : 'النادي مغلق في هذا اليوم'}: {closure.reason}
                        <Button size="sm" variant="outline" className="ms-2" icon={<RotateCcw className="size-4" />} onClick={() => router.delete(route('club.shifts.closures.destroy', closure.id), done)}>
                            إعادة فتح
                        </Button>
                    </Notice>
                ) : null}

                <ul className="divide-y divide-line rounded-xl border border-line">
                    {people.length === 0 && <li className="px-3 py-3 text-sm text-muted">لا أحد في هذه الفترة في هذا اليوم.</li>}
                    {people.map((p) => (
                        <li key={p.day_id} className="space-y-2 px-3 py-3">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium">{p.employee}</span>
                                {p.status === 'leave' && <Badge tone="violet">إجازة</Badge>}
                                {(p.starts_at !== shift.starts_at || p.ends_at !== shift.ends_at) && <Badge tone="blue"><span className="whitespace-nowrap">{span(p.starts_at, p.ends_at)}</span></Badge>}
                                {p.changed && <Badge tone="gray">تغيير عن الجدول</Badge>}
                                <span className="flex-1" />
                                {p.status === 'work' ? (
                                    <Button size="sm" variant="outline" icon={<CalendarOff className="size-4" />} onClick={() => change(p, { status: 'leave' })}>إجازة</Button>
                                ) : (
                                    <Button size="sm" variant="outline" icon={<RotateCcw className="size-4" />} onClick={() => change(p, { status: 'work' })}>دوام</Button>
                                )}
                                <Button size="sm" variant="outline" onClick={() => { setTimesFor(p); setTimes({ starts_at: p.starts_at, ends_at: p.ends_at }); }}>وقت هذا اليوم</Button>
                                <Button size="sm" variant="outline" icon={<ArrowLeftRight className="size-4" />} onClick={() => onSwap(p)}>تبديل</Button>
                                <Button size="sm" variant="ghost" icon={<UserRoundX className="size-4" />} onClick={() => router.delete(route('club.shifts.days.remove', p.day_id), { ...done, data: withReason })} aria-label="إزالة من هذا اليوم" />
                            </div>
                            {timesFor?.day_id === p.day_id && (
                                <div className="flex flex-wrap items-end gap-2">
                                    <Field label="من"><Input type="time" dir="ltr" value={times.starts_at} onChange={(e) => setTimes({ ...times, starts_at: e.target.value })} /></Field>
                                    <Field label="إلى"><Input type="time" dir="ltr" value={times.ends_at} onChange={(e) => setTimes({ ...times, ends_at: e.target.value })} /></Field>
                                    <Button size="sm" onClick={() => { change(p, times); setTimesFor(null); }}>حفظ لهذا اليوم فقط</Button>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>

                <div className="flex items-end gap-2">
                    <Field label="إضافة موظفة لهذا اليوم" className="flex-1" error={errors.employee_id}>
                        <Select value={adding} onChange={(e) => setAdding(e.target.value)} placeholder="اختاري">
                            {free.map((e) => <option key={e.id} value={e.id}>{e.name}{e.status === 'on_leave' ? ' (في إجازة)' : ''}</option>)}
                        </Select>
                    </Field>
                    <Button icon={<Plus className="size-4" />} disabled={!adding} onClick={() => router.post(route('club.shifts.days.assign'), { shift_id: shift.id, date, employee_id: adding, ...withReason }, { ...done, onSuccess: () => { setAdding(''); setErrors({}); } })}>
                        إضافة
                    </Button>
                </div>

                {!closure && shift.kind === 'work' && (
                    <CancelForDay date={date} shiftId={shift.id} onError={setErrors} />
                )}
            </div>
        </Modal>
    );
}

function CancelForDay({ date, shiftId, onError }: { date: string; shiftId: number; onError: (e: Record<string, string>) => void }) {
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    if (!open) {
        return <Button variant="ghost" size="sm" icon={<Trash2 className="size-4" />} onClick={() => setOpen(true)}>هذه الفترة غير مطلوبة في هذا اليوم</Button>;
    }

    return (
        <div className="flex items-end gap-2 rounded-xl border border-line p-3">
            <Field label="لماذا؟" className="flex-1" required><Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="مثل: صيانة" /></Field>
            <Button variant="outline" disabled={!reason.trim()} onClick={() => router.post(route('club.shifts.closures.store'), { date, shift_id: shiftId, reason }, { ...opts, onError })}>إلغاء الفترة لهذا اليوم</Button>
        </div>
    );
}
