import { useState } from 'react';
import { router } from '@inertiajs/react';
import { CalendarClock, ClipboardPen, Plus } from 'lucide-react';
import { Badge, Button, EmptyState, Field, Input, Modal, Notice, Select, Textarea } from '@/Components/ui';
import { date, time, WEEKDAYS } from '@/lib/format';
import { ExerciseRow } from './ProgramEditor';
import { emptyExercise, logRowsFrom, prescription, type ExerciseForm, type Log, type Program } from './trainingLabels';

export type OpenSession = { id: number; starts_at: string; ends_at: string; status: string; started: boolean; trainer: string | null; can_log: boolean };

/** «الأربعاء» alone: the date beside it already gives the day and month. */
const weekday = (day: string) => WEEKDAYS[new Date(`${day.slice(0, 10)}T00:00:00`).getDay()];

/**
 * «سجل الجلسات»: her private training sessions to log (still open, or marked done without a log), every log newest
 * first, and «تسجيل جلسة» — on its own, or on one of the sessions, which it closes as completed.
 */
export default function LogsTab({ memberId, logs, sessions, program, canCloseEarly, today }: {
    memberId: number;
    logs: Log[];
    sessions: OpenSession[];
    program: Program | null;
    canCloseEarly: boolean;
    today: string;
}) {
    const [logging, setLogging] = useState<OpenSession | 'free' | null>(null);

    return (
        <div className="space-y-4">
            <div className="flex justify-end">
                <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setLogging('free')}>تسجيل جلسة</Button>
            </div>

            {sessions.length > 0 && (
                <div>
                    <p className="mb-2 text-sm font-medium">جلسات التدريب الشخصي</p>
                    <ul className="space-y-2">
                        {sessions.map((s) => {
                            const early = !s.started && !canCloseEarly;
                            return (
                                <li key={s.id} className={s.started ? 'flex flex-wrap items-center justify-between gap-2 rounded-[12px] border border-amber-200 bg-amber-50/50 p-3' : 'flex flex-wrap items-center justify-between gap-2 rounded-[12px] border border-line p-3'}>
                                    <div className="text-sm">
                                        <p className="font-medium">
                                            <CalendarClock className="me-1 inline size-3.5 text-muted" />
                                            {s.starts_at.slice(0, 10) === today ? 'اليوم' : weekday(s.starts_at)} · <span className="num">{date(s.starts_at.slice(0, 10))}</span> · {time(s.starts_at)}
                                        </p>
                                        <p className="text-xs text-muted">{s.trainer ?? '—'}{s.status === 'completed' && ' · تمت بلا تسجيل'}</p>
                                    </div>
                                    {s.can_log && (early ? (
                                        <span className="text-xs text-muted">تُسجَّل في موعدها</span>
                                    ) : (
                                        <Button size="sm" variant="success" icon={<ClipboardPen className="size-3.5" />} onClick={() => setLogging(s)}>تسجيل الجلسة</Button>
                                    ))}
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}

            {logs.length === 0 ? (
                <EmptyState title="لا جلسات مسجّلة بعد" description="سجّلي ما تمرّنت عليه في كل جلسة: التمارين والأوزان والمجهود وملاحظاتك." />
            ) : (
                <ul className="space-y-2">
                    {logs.map((l) => (
                        <li key={l.id} className="rounded-[12px] border border-line p-3">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <p className="text-sm font-medium">{weekday(l.logged_on)} · <span className="num">{date(l.logged_on)}</span></p>
                                <div className="flex flex-wrap gap-1.5">
                                    {l.pt_session_id && <Badge tone="green">جلسة تدريب شخصي</Badge>}
                                    {l.effort && <Badge tone="blue">المجهود <span className="num">{l.effort}</span>/10</Badge>}
                                </div>
                            </div>
                            {l.exercises.length > 0 && (
                                <ul className="mt-2 space-y-1 text-sm">
                                    {l.exercises.map((e, i) => (
                                        <li key={i} className="flex flex-wrap justify-between gap-x-3">
                                            <span>{e.name}</span>
                                            <span className="text-xs text-muted"><bdi className="num">{prescription(e)}</bdi>{e.notes ? ` · ${e.notes}` : ''}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {l.notes && <p className="mt-2 whitespace-pre-line text-sm">{l.notes}</p>}
                            <p className="mt-1 text-xs text-muted">
                                {l.recorder ?? ''}
                                {l.program_version ? <> · البرنامج: النسخة <span className="num">{l.program_version}</span></> : null}
                            </p>
                        </li>
                    ))}
                </ul>
            )}

            {logging && (
                <LogForm
                    memberId={memberId}
                    session={logging === 'free' ? null : logging}
                    program={program}
                    canCloseEarly={canCloseEarly}
                    today={today}
                    onClose={() => setLogging(null)}
                />
            )}
        </div>
    );
}

function LogForm({ memberId, session, program, canCloseEarly, today, onClose }: { memberId: number; session: OpenSession | null; program: Program | null; canCloseEarly: boolean; today: string; onClose: () => void }) {
    const [day, setDay] = useState('');
    const [loggedOn, setLoggedOn] = useState(today);
    const [rows, setRows] = useState<ExerciseForm[]>([emptyExercise()]);
    const [effort, setEffort] = useState('');
    const [notes, setNotes] = useState('');
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const early = session !== null && session.status === 'scheduled' && !session.started && canCloseEarly;

    const pickDay = (value: string) => {
        setDay(value);
        if (value !== '' && program) setRows(logRowsFrom(program.days[Number(value)]));
    };
    const submit = () => {
        setBusy(true);
        router.post(route('club.training.logs.store', memberId), {
            pt_session_id: session?.id ?? null,
            logged_on: session ? null : loggedOn,
            program_id: day !== '' && program ? program.id : null,
            exercises: rows.map((r) => ({ name: r.name, sets: r.sets, reps: r.reps, weight: r.weight, notes: r.notes })),
            effort: effort || null,
            notes,
            reason: early ? reason : null,
        }, {
            preserveScroll: true,
            onSuccess: onClose,
            onError: setErrors,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Modal
            open
            onClose={onClose}
            size="wide"
            title={session ? 'تسجيل جلسة التدريب الشخصي' : 'تسجيل جلسة'}
            footer={<><Button loading={busy} onClick={submit}>{session?.status === 'scheduled' ? 'حفظ وإنهاء الجلسة' : 'حفظ'}</Button><Button variant="outline" onClick={onClose}>إلغاء</Button></>}
        >
            <div className="space-y-4">
                {session && (
                    <Notice tone="blue">
                        جلسة <span className="num">{date(session.starts_at.slice(0, 10))}</span> · {time(session.starts_at)}
                        {session.status === 'scheduled' ? ' — تُغلق مكتملة بالحفظ.' : ''}
                    </Notice>
                )}
                {(errors.pt_session_id || errors.error) && <Notice tone="red">{errors.pt_session_id ?? errors.error}</Notice>}
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    {!session && (
                        <Field label="التاريخ" error={errors.logged_on}>
                            <Input type="date" value={loggedOn} max={today} onChange={(e) => setLoggedOn(e.target.value)} />
                        </Field>
                    )}
                    {program && program.days.length > 0 && (
                        <Field label="من البرنامج" error={errors.program_id} hint="تُملأ التمارين من اليوم المختار">
                            <Select value={day} onChange={(e) => pickDay(e.target.value)} placeholder="بلا يوم من البرنامج">
                                <option value="">بلا يوم من البرنامج</option>
                                {program.days.map((d, i) => <option key={i} value={String(i)}>{d.name || `اليوم ${i + 1}`}{d.focus ? ` · ${d.focus}` : ''}</option>)}
                            </Select>
                        </Field>
                    )}
                    <Field label="المجهود (1-10)" error={errors.effort}>
                        <Input type="number" inputMode="numeric" min="1" max="10" value={effort} onChange={(e) => setEffort(e.target.value)} />
                    </Field>
                </div>

                <div className="space-y-2">
                    {rows.map((r, i) => (
                        <ExerciseRow
                            key={i}
                            value={r}
                            prefix={`exercises.${i}.`}
                            errors={errors}
                            onChange={(v) => setRows(rows.map((x, j) => (j === i ? { ...x, ...v } : x)))}
                            onRemove={rows.length > 1 ? () => setRows(rows.filter((_, j) => j !== i)) : undefined}
                        />
                    ))}
                    {rows.length < 40 && <Button type="button" size="sm" variant="ghost" icon={<Plus className="size-4" />} onClick={() => setRows([...rows, emptyExercise()])}>تمرين</Button>}
                </div>

                <Field label="ملاحظات الجلسة" error={errors.notes}>
                    <Textarea rows={3} maxLength={2000} value={notes} onChange={(e) => setNotes(e.target.value)} />
                </Field>
                {early && (
                    <Field label="سبب الإغلاق قبل الموعد" error={errors.reason} required>
                        <Input value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} />
                    </Field>
                )}
            </div>
        </Modal>
    );
}
