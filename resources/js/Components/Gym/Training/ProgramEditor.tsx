import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { Button, Field, Input, Select, Textarea } from '@/Components/ui';
import { emptyExercise, GOALS, type DayForm, type ExerciseForm, type ProgramForm } from './trainingLabels';

/** Moves the item at `i` by `by` places (−1 up, +1 down). */
function moved<T>(items: T[], i: number, by: number): T[] {
    const next = [...items];
    const [item] = next.splice(i, 1);
    next.splice(i + by, 0, item);
    return next;
}

/**
 * The program as the trainer writes it: a title, goal and dates, then the days in order, each with its exercises
 * (name, sets, reps, weight, rest, a note), added, removed and moved up or down. Saved, it becomes a new version.
 */
export default function ProgramEditor({ value, onChange, errors }: { value: ProgramForm; onChange: (v: ProgramForm) => void; errors: Record<string, string | undefined> }) {
    const set = <K extends keyof ProgramForm>(key: K, v: ProgramForm[K]) => onChange({ ...value, [key]: v });
    const setDay = (i: number, day: Partial<DayForm>) => set('days', value.days.map((d, j) => (j === i ? { ...d, ...day } : d)));
    const setExercise = (i: number, k: number, ex: Partial<ExerciseForm>) => setDay(i, { exercises: value.days[i].exercises.map((e, j) => (j === k ? { ...e, ...ex } : e)) });

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Field label="عنوان البرنامج" error={errors.title}>
                    <Input value={value.title} maxLength={120} placeholder="مثلًا: تقسيم ثلاثة أيام" onChange={(e) => set('title', e.target.value)} />
                </Field>
                <Field label="الهدف" error={errors.goal}>
                    <Select value={value.goal} onChange={(e) => set('goal', e.target.value)} placeholder="—">
                        <option value="">—</option>
                        {Object.entries(GOALS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </Select>
                </Field>
                <Field label="يبدأ في" error={errors.starts_on}>
                    <Input type="date" value={value.starts_on} onChange={(e) => set('starts_on', e.target.value)} />
                </Field>
                <Field label="ينتهي في (اختياري)" error={errors.ends_on}>
                    <Input type="date" value={value.ends_on} onChange={(e) => set('ends_on', e.target.value)} />
                </Field>
            </div>

            <div className="space-y-3">
                {value.days.map((day, i) => (
                    <div key={i} className="rounded-[12px] border border-line p-3">
                        <div className="flex flex-wrap items-end gap-2">
                            <Field label={`اليوم ${i + 1}`} error={errors[`days.${i}.name`]} className="min-w-36 flex-1">
                                <Input value={day.name} maxLength={60} onChange={(e) => setDay(i, { name: e.target.value })} />
                            </Field>
                            <Field label="التركيز" error={errors[`days.${i}.focus`]} className="min-w-36 flex-1">
                                <Input value={day.focus} maxLength={120} placeholder="مثلًا: الجزء السفلي" onChange={(e) => setDay(i, { focus: e.target.value })} />
                            </Field>
                            <div className="flex gap-1 pb-0.5">
                                <Button type="button" size="sm" variant="ghost" aria-label="اليوم لأعلى" disabled={i === 0} onClick={() => set('days', moved(value.days, i, -1))} icon={<ArrowUp className="size-4" />} />
                                <Button type="button" size="sm" variant="ghost" aria-label="اليوم لأسفل" disabled={i === value.days.length - 1} onClick={() => set('days', moved(value.days, i, 1))} icon={<ArrowDown className="size-4" />} />
                                <Button type="button" size="sm" variant="ghost" aria-label="حذف اليوم" disabled={value.days.length === 1} onClick={() => set('days', value.days.filter((_, j) => j !== i))} icon={<Trash2 className="size-4" />} />
                            </div>
                        </div>

                        <div className="mt-3 space-y-2">
                            {day.exercises.map((ex, k) => (
                                <ExerciseRow
                                    key={k}
                                    value={ex}
                                    prefix={`days.${i}.exercises.${k}.`}
                                    errors={errors}
                                    onChange={(v) => setExercise(i, k, v)}
                                    onUp={k > 0 ? () => setDay(i, { exercises: moved(day.exercises, k, -1) }) : undefined}
                                    onDown={k < day.exercises.length - 1 ? () => setDay(i, { exercises: moved(day.exercises, k, 1) }) : undefined}
                                    onRemove={day.exercises.length > 1 ? () => setDay(i, { exercises: day.exercises.filter((_, j) => j !== k) }) : undefined}
                                    withRest
                                />
                            ))}
                            {day.exercises.length < 30 && (
                                <Button type="button" size="sm" variant="ghost" icon={<Plus className="size-4" />} onClick={() => setDay(i, { exercises: [...day.exercises, emptyExercise()] })}>تمرين</Button>
                            )}
                        </div>
                    </div>
                ))}
                {errors.days && <p className="text-xs text-red-600">{errors.days}</p>}
                {value.days.length < 7 && (
                    <Button type="button" size="sm" variant="outline" icon={<Plus className="size-4" />} onClick={() => set('days', [...value.days, { name: `اليوم ${value.days.length + 1}`, focus: '', exercises: [emptyExercise()] }])}>
                        يوم
                    </Button>
                )}
            </div>

            <Field label="تعليمات عامة" error={errors.instructions}>
                <Textarea rows={3} maxLength={2000} value={value.instructions} placeholder="الإحماء، التدرّج في الأوزان، ما تنتبه له…" onChange={(e) => set('instructions', e.target.value)} />
            </Field>
        </div>
    );
}

/** One exercise row (the program's, with its rest; the log's, without). Stacks on a phone, one line on a wide screen. */
export function ExerciseRow({ value, onChange, errors, prefix, onUp, onDown, onRemove, withRest = false }: {
    value: ExerciseForm;
    onChange: (v: Partial<ExerciseForm>) => void;
    errors: Record<string, string | undefined>;
    prefix: string;
    onUp?: () => void;
    onDown?: () => void;
    onRemove?: () => void;
    withRest?: boolean;
}) {
    const err = (key: string) => errors[prefix + key];
    return (
        <div className="grid grid-cols-6 items-end gap-2 rounded-[10px] bg-canvas p-2 sm:grid-cols-12">
            <Field label="التمرين" error={err('name')} className="col-span-6 sm:col-span-3">
                <Input value={value.name} maxLength={120} onChange={(e) => onChange({ name: e.target.value })} />
            </Field>
            <Field label="مجموعات" error={err('sets')} className="col-span-2 sm:col-span-1">
                <Input type="number" inputMode="numeric" min="1" max="20" value={value.sets} onChange={(e) => onChange({ sets: e.target.value })} />
            </Field>
            <Field label="تكرار" error={err('reps')} className="col-span-2 sm:col-span-2">
                <Input value={value.reps} maxLength={20} placeholder="10-12" onChange={(e) => onChange({ reps: e.target.value })} />
            </Field>
            <Field label="الوزن" error={err('weight')} className="col-span-2 sm:col-span-2">
                <Input value={value.weight} maxLength={30} placeholder="20 كجم" onChange={(e) => onChange({ weight: e.target.value })} />
            </Field>
            {withRest && (
                <Field label="راحة" error={err('rest')} className="col-span-2 sm:col-span-1">
                    <Input value={value.rest} maxLength={20} placeholder="60ث" onChange={(e) => onChange({ rest: e.target.value })} />
                </Field>
            )}
            <Field label="ملاحظة" error={err('notes')} className={withRest ? 'col-span-4 sm:col-span-2' : 'col-span-6 sm:col-span-3'}>
                <Input value={value.notes} maxLength={300} onChange={(e) => onChange({ notes: e.target.value })} />
            </Field>
            <div className="col-span-6 flex justify-end gap-1 pb-0.5 sm:col-span-1">
                {(onUp || onDown) && (
                    <>
                        <Button type="button" size="sm" variant="ghost" aria-label="لأعلى" disabled={!onUp} onClick={onUp} icon={<ArrowUp className="size-4" />} />
                        <Button type="button" size="sm" variant="ghost" aria-label="لأسفل" disabled={!onDown} onClick={onDown} icon={<ArrowDown className="size-4" />} />
                    </>
                )}
                <Button type="button" size="sm" variant="ghost" aria-label="حذف التمرين" disabled={!onRemove} onClick={onRemove} icon={<Trash2 className="size-4" />} />
            </div>
        </div>
    );
}
