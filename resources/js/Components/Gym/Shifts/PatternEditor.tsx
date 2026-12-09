import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Button, Field, Input, Modal, Notice, Select } from '@/Components/ui';
import { WEEKDAYS } from '@/lib/format';
import { span, WEEK_ORDER, type ShiftDef } from '@/lib/shifts';
import { cn } from '@/lib/cn';

type Employee = { id: number; name: string; status: string };

/**
 * The weekly roster that repeats: for one shift, who is on it each day of the week, from a date after today. Past days
 * and today never change; days changed by hand keep their change.
 */
export default function PatternEditor({ shifts, employees, pattern, tomorrow, onClose }: { shifts: ShiftDef[]; employees: Employee[]; pattern: Record<string, number[]>; tomorrow: string; onClose: () => void }) {
    const work = shifts.filter((s) => s.kind === 'work' && !s.archived);
    const [shiftId, setShiftId] = useState(work[0]?.id ?? 0);
    const daysOf = (id: number) => Object.fromEntries(WEEK_ORDER.map((d) => [d, pattern[`${id}|${d}`] ?? []])) as Record<number, number[]>;
    const form = useForm({ shift_id: shiftId, from: tomorrow, days: daysOf(shiftId) });

    const pickShift = (id: number) => {
        setShiftId(id);
        form.setData({ ...form.data, shift_id: id, days: daysOf(id) });
    };
    const toggle = (day: number, employeeId: number) => {
        const now = form.data.days[day] ?? [];
        form.setData('days', { ...form.data.days, [day]: now.includes(employeeId) ? now.filter((x) => x !== employeeId) : [...now, employeeId] });
    };
    const shift = work.find((s) => s.id === shiftId);

    return (
        <Modal open onClose={onClose} size="large" title="الجدول الثابت" description="من يعمل في كل فترة في كل يوم من أيام الأسبوع. يتكرر وحده كل أسبوع."
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button loading={form.processing} disabled={!shift} onClick={() => form.put(route('club.shifts.pattern'), { preserveScroll: true, onSuccess: onClose })}>حفظ</Button></>}>
            {work.length === 0 ? (
                <Notice tone="amber">عرّفي الفترات أولًا من «الفترات».</Notice>
            ) : (
                <div className="space-y-4">
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="الفترة">
                            <Select value={String(shiftId)} onChange={(e) => pickShift(Number(e.target.value))}>
                                {work.map((s) => <option key={s.id} value={s.id}>{s.name} ({span(s.starts_at, s.ends_at)})</option>)}
                            </Select>
                        </Field>
                        <Field label="يسري من" error={form.errors.from} hint="من الغد أو بعده؛ اليوم يُغيَّر من خانته.">
                            <Input type="date" dir="ltr" min={tomorrow} value={form.data.from} onChange={(e) => form.setData('from', e.target.value)} />
                        </Field>
                    </div>
                    {shift && <p className="text-sm text-muted">{shift.name} <span className="whitespace-nowrap">{span(shift.starts_at, shift.ends_at)}</span></p>}
                    <ul className="divide-y divide-line rounded-xl border border-line">
                        {WEEK_ORDER.map((day) => (
                            <li key={day} className="flex flex-wrap items-center gap-2 px-3 py-2.5">
                                <span className="w-20 shrink-0 font-medium">{WEEKDAYS[day]}</span>
                                {employees.map((e) => {
                                    const on = (form.data.days[day] ?? []).includes(e.id);
                                    return (
                                        <button key={e.id} type="button" onClick={() => toggle(day, e.id)} aria-pressed={on}
                                            className={cn('rounded-full border px-3 py-1 text-sm transition-colors', on ? 'border-brand bg-brand text-white' : 'border-line text-ink hover:bg-brand-50')}>
                                            {e.name}
                                        </button>
                                    );
                                })}
                                {(form.data.days[day] ?? []).length === 0 && <span className="text-xs text-muted">لا دوام</span>}
                            </li>
                        ))}
                    </ul>
                    {Object.keys(form.errors).filter((k) => k !== 'from').length > 0 && <Notice tone="red">{Object.values(form.errors)[0]}</Notice>}
                </div>
            )}
        </Modal>
    );
}
