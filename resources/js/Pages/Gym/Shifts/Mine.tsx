import { useState, type FormEvent } from 'react';
import { router, useForm } from '@inertiajs/react';
import { ArrowLeftRight, Check, Fingerprint, LogIn, TriangleAlert, Undo2, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, CardHeader, Field, Input, Modal, Notice, PageHeader, Select, StatCard, Textarea } from '@/Components/ui';
import { dayName, time } from '@/lib/format';
import { minutes, requestTone, span, stateLabel, stateTone, type Person } from '@/lib/shifts';
import { cn } from '@/lib/cn';
import type { ShiftRequestRow } from './Requests';

type MyDay = { day_id: number; date: string; shift: string | null; starts_at: string; ends_at: string };
type ColleagueDay = MyDay & { employee_id: number; employee: string | null };
type RosterShift = { name: string | null; color: string | null; starts_at: string; ends_at: string; people: string[]; mine: boolean };
type Month = { planned_days: number; present_days: number; absent_days: number; leave_days: number; late_count: number; late_minutes: number; early_count: number; early_minutes: number; planned_hours: number; worked_hours: number; outside_hours: number };

type Props = {
    employee: { id: number; name: string };
    today_date: string;
    today: (Person & { shift: string | null })[];
    roster: Record<string, RosterShift[]>;
    from: string;
    my_days: MyDay[];
    colleague_days: ColleagueDay[];
    colleagues: { id: number; name: string }[];
    punches: { id: number; date: string; in: string; out: string | null }[];
    requests: ShiftRequestRow[];
    to_answer: ShiftRequestRow[];
    month: Month;
    correction_days: number;
};

type Kind = 'swap' | 'cover' | 'emergency' | 'correction';

function addDays(iso: string, by: number): string {
    const d = new Date(`${iso}T00:00:00`);
    d.setDate(d.getDate() + by);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

const dayLabel = (d: MyDay) => `${dayName(d.date)} · ${d.shift ?? ''} ${span(d.starts_at, d.ends_at)}`;

/** «دوامي»: her day, her two weeks, her requests and her month — her own numbers only. */
export default function MyShifts(props: Props) {
    const { employee, today_date, today, roster, from, requests, to_answer, month } = props;
    const [asking, setAsking] = useState<Kind | null>(null);
    const days = Array.from({ length: 14 }, (_, i) => addDays(from, i));

    return (
        <ClubLayout title="دوامي">
            <PageHeader title="دوامي" subtitle={employee.name} />

            <div className="space-y-4">
                <Card>
                    <CardHeader title={`اليوم — ${dayName(today_date)}`} actions={<Button size="sm" variant="outline" icon={<LogIn className="size-4" />} onClick={() => router.post(route('club.staff-attendance.punch'), {}, { preserveScroll: true })}>تسجيل حضوري/انصرافي</Button>} />
                    {today.length === 0 ? <p className="text-sm text-muted">لا دوام لكِ اليوم.</p> : (
                        <ul className="space-y-2">
                            {today.map((p) => (
                                <li key={p.day_id} className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">{p.shift}</span>
                                    <span className="whitespace-nowrap text-sm text-muted">{span(p.starts_at, p.ends_at)}</span>
                                    <Badge tone={stateTone(p)}>{stateLabel(p)}</Badge>
                                    {p.in && <span className="text-xs text-muted">دخلتِ <bdi>{time(p.in)}</bdi>{p.out && <> · خرجتِ <bdi>{time(p.out)}</bdi></>}</span>}
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>

                {to_answer.length > 0 && (
                    <Card>
                        <CardHeader title="طلبات تنتظر ردّك" />
                        <ul className="divide-y divide-line">
                            {to_answer.map((r) => (
                                <li key={r.id} className="flex flex-wrap items-center gap-2 py-3">
                                    <div className="min-w-0 flex-1">
                                        <p className="font-medium">{r.employee} — {r.type_label}</p>
                                        <p className="text-sm">{r.summary}</p>
                                        <p className="text-xs text-muted">السبب: {r.reason}</p>
                                    </div>
                                    <Button size="sm" icon={<Check className="size-4" />} onClick={() => router.post(route('club.my-shifts.requests.answer', r.id), { accept: true }, { preserveScroll: true })}>موافقة</Button>
                                    <Button size="sm" variant="outline" icon={<X className="size-4" />} onClick={() => router.post(route('club.my-shifts.requests.answer', r.id), { accept: false }, { preserveScroll: true })}>اعتذار</Button>
                                </li>
                            ))}
                        </ul>
                    </Card>
                )}

                <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                    <Button variant="outline" icon={<ArrowLeftRight className="size-4" />} onClick={() => setAsking('swap')}>طلب تبديل</Button>
                    <Button variant="outline" icon={<TriangleAlert className="size-4" />} onClick={() => setAsking('emergency')}>تغيير طارئ</Button>
                    <Button variant="outline" icon={<Fingerprint className="size-4" />} onClick={() => setAsking('correction')}>تصحيح بصمة</Button>
                </div>

                <Card>
                    <CardHeader title="أسبوعي والأسبوع القادم" />
                    <ul className="divide-y divide-line">
                        {days.map((d) => {
                            const shifts = roster[d] ?? [];
                            return (
                                <li key={d} className={cn('py-2.5', d === today_date && 'rounded-lg bg-brand-50/50 px-2')}>
                                    <p className={cn('text-sm font-medium', d < today_date && 'text-muted')}>{dayName(d)}</p>
                                    {shifts.length === 0 ? <p className="text-xs text-muted">لا دوام</p> : (
                                        <ul className="mt-1 space-y-0.5">
                                            {shifts.map((s, i) => (
                                                <li key={i} className={cn('flex flex-wrap items-center gap-x-2 text-sm', s.mine ? 'font-semibold' : 'text-muted')}>
                                                    <span className="size-2 rounded-full" style={{ background: s.color ?? '#9ca3af' }} />
                                                    <span>{s.name}</span>
                                                    <span className="whitespace-nowrap text-xs">{span(s.starts_at, s.ends_at)}</span>
                                                    <span className="text-xs">— {s.people.join('، ')}</span>
                                                    {s.mine && <Badge tone="brand">دوامك</Badge>}
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </Card>

                <Card>
                    <CardHeader title="شهري حتى اليوم" subtitle="أرقامك أنتِ فقط. لا يُخصم شيء من الراتب." />
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <StatCard label="أيام الحضور" value={month.present_days} hint={`من ${month.planned_days} يوم دوام`} />
                        <StatCard label="مرات التأخير" value={month.late_count} hint={month.late_count ? `مجموعها ${minutes(month.late_minutes)}` : undefined} tone={month.late_count ? 'amber' : 'green'} />
                        <StatCard label="مرات الخروج المبكر" value={month.early_count} hint={month.early_count ? `مجموعها ${minutes(month.early_minutes)}` : undefined} tone={month.early_count ? 'amber' : 'green'} />
                        <StatCard label="أيام الغياب" value={month.absent_days} tone={month.absent_days ? 'red' : 'green'} />
                        <StatCard label="أيام الإجازة" value={month.leave_days} tone="violet" />
                        <StatCard label="ساعات العمل" value={month.worked_hours} hint={`من ${month.planned_hours} ساعة مخططة`} tone="blue" />
                        <StatCard label="خارج الدوام (ساعة)" value={month.outside_hours} tone="gray" />
                    </div>
                </Card>

                {requests.length > 0 && (
                    <Card>
                        <CardHeader title="طلباتي" />
                        <ul className="divide-y divide-line">
                            {requests.map((r) => (
                                <li key={r.id} className="flex flex-wrap items-center gap-2 py-2.5">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-2"><Badge tone="gray">{r.type_label}</Badge><Badge tone={requestTone(r.status)}>{r.status_label}</Badge></div>
                                        <p className="mt-1 text-sm">{r.summary}</p>
                                        {r.decision_note && <p className="text-xs text-muted">ملاحظة الإدارة: {r.decision_note}</p>}
                                    </div>
                                    {(r.status === 'pending' || r.status === 'awaiting_colleague') && (
                                        <Button size="sm" variant="ghost" icon={<Undo2 className="size-4" />} onClick={() => router.post(route('club.my-shifts.requests.withdraw', r.id), {}, { preserveScroll: true })}>سحب</Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </Card>
                )}
            </div>

            {asking && <RequestDialog kind={asking} setKind={setAsking} {...props} onClose={() => setAsking(null)} />}
        </ClubLayout>
    );
}

function RequestDialog({ kind, setKind, my_days, colleague_days, colleagues, punches, today_date, correction_days, onClose }: Props & { kind: Kind; setKind: (k: Kind) => void; onClose: () => void }) {
    const form = useForm({
        type: kind as Kind,
        shift_day_id: '',
        colleague_day_id: '',
        colleague_id: '',
        change: { kind: 'absent', time: '', date: today_date, in: '', out: '', staff_attendance_id: '' },
        reason: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const type = form.data.type;
    const pick = (t: Kind) => { setKind(t); form.setData('type', t); form.clearErrors(); };
    const change = (key: keyof typeof form.data.change, value: string) => form.setData('change', { ...form.data.change, [key]: value });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.my-shifts.requests.store'), { preserveScroll: true, onSuccess: onClose });
    };
    const dayPunches = punches.filter((p) => p.date === form.data.change.date);
    const minDate = addDays(today_date, -correction_days);

    return (
        <Modal open onClose={onClose} title="طلب جديد" description="يصل للإدارة، وطلب التبديل يمر على زميلتك أولًا."
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button type="submit" form="shift-request" loading={form.processing}>إرسال</Button></>}>
            <form id="shift-request" onSubmit={submit} className="space-y-4">
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    {([['swap', 'تبديل'], ['cover', 'زميلة تغطي'], ['emergency', 'تغيير طارئ'], ['correction', 'تصحيح بصمة']] as [Kind, string][]).map(([k, label]) => (
                        <button key={k} type="button" aria-pressed={type === k} onClick={() => pick(k)}
                            className={cn('rounded-xl border px-3 py-2 text-sm', type === k ? 'border-brand bg-brand text-white' : 'border-line hover:bg-brand-50')}>{label}</button>
                    ))}
                </div>

                {type !== 'correction' && (
                    <Field label="أي يوم من دوامك" required error={errors.shift_day_id}>
                        <Select value={form.data.shift_day_id} onChange={(e) => form.setData('shift_day_id', e.target.value)} placeholder="اختاري">
                            {my_days.map((d) => <option key={d.day_id} value={d.day_id}>{dayLabel(d)}</option>)}
                        </Select>
                    </Field>
                )}
                {type !== 'correction' && my_days.length === 0 && <Notice tone="gray">لا أيام دوام قادمة لكِ في الجدول.</Notice>}

                {type === 'swap' && (
                    <Field label="مقابل يوم زميلة" required error={errors.colleague_day_id} hint="كل واحدة تأخذ يوم الأخرى، بعد موافقة الزميلة ثم الإدارة.">
                        <Select value={form.data.colleague_day_id} onChange={(e) => form.setData('colleague_day_id', e.target.value)} placeholder="اختاري">
                            {colleague_days.map((d) => <option key={d.day_id} value={d.day_id}>{d.employee} — {dayLabel(d)}</option>)}
                        </Select>
                    </Field>
                )}

                {type === 'cover' && (
                    <Field label="الزميلة التي تغطي" required error={errors.colleague_id}>
                        <Select value={form.data.colleague_id} onChange={(e) => form.setData('colleague_id', e.target.value)} placeholder="اختاري">
                            {colleagues.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </Select>
                    </Field>
                )}

                {type === 'emergency' && (
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="ما الذي سيتغير" error={errors['change.kind']}>
                            <Select value={form.data.change.kind} onChange={(e) => change('kind', e.target.value)}>
                                <option value="absent">لن أحضر هذا اليوم</option>
                                <option value="leave_at">سأخرج الساعة…</option>
                                <option value="arrive_at">سأصل الساعة…</option>
                            </Select>
                        </Field>
                        {form.data.change.kind !== 'absent' && (
                            <Field label="الساعة" required error={errors['change.time']}><Input type="time" dir="ltr" value={form.data.change.time} onChange={(e) => change('time', e.target.value)} /></Field>
                        )}
                    </div>
                )}

                {type === 'correction' && (
                    <>
                        <Field label="اليوم" required error={errors['change.date']} hint={`لأيام آخر ${correction_days} يومًا.`}>
                            <Input type="date" dir="ltr" min={minDate} max={today_date} value={form.data.change.date} onChange={(e) => change('date', e.target.value)} />
                        </Field>
                        {dayPunches.length > 0 && (
                            <Field label="البصمة التي تُصحَّح" hint="فارغ: بصمة جديدة لم تُسجَّل.">
                                <Select value={form.data.change.staff_attendance_id} onChange={(e) => change('staff_attendance_id', e.target.value)}>
                                    <option value="">بصمة جديدة</option>
                                    {dayPunches.map((p) => <option key={p.id} value={p.id}>{time(p.in)} – {p.out ? time(p.out) : 'بلا انصراف'}</option>)}
                                </Select>
                            </Field>
                        )}
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="الحضور الصحيح" required error={errors['change.in']}><Input type="time" dir="ltr" value={form.data.change.in} onChange={(e) => change('in', e.target.value)} /></Field>
                            <Field label="الانصراف الصحيح" error={errors['change.out']}><Input type="time" dir="ltr" value={form.data.change.out} onChange={(e) => change('out', e.target.value)} /></Field>
                        </div>
                    </>
                )}

                <Field label="السبب" required error={errors.reason}><Textarea rows={2} maxLength={255} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} /></Field>
                {errors.request && <Notice tone="red">{errors.request}</Notice>}
            </form>
        </Modal>
    );
}
