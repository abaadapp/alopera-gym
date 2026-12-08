import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Check, NotebookPen } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import MeasurementForm, { emptyMeasurement, type MeasurementValues } from '@/Components/Gym/Nutrition/MeasurementForm';
import PlanEditor from '@/Components/Gym/Nutrition/PlanEditor';
import { emptyPlan, planFrom, type Measurement, type Plan, type PlanForm } from '@/Components/Gym/Nutrition/nutritionLabels';
import { BackLink, Button, Card, CardHeader, Field, Input, Notice, PageHeader, Switch, Textarea } from '@/Components/ui';
import { cn } from '@/lib/cn';
import { date, dayName, time } from '@/lib/format';
import type { NutritionRow } from './Index';

type Props = {
    session: { id: number; starts_at: string; ends_at: string; started: boolean };
    subscription: NutritionRow;
    last_measurement: Measurement | null;
    current_plan: Plan | null;
    remaining: number;
    can_close_early: boolean;
};

/**
 * «ابدئي الجلسة» (#290): the whole follow-up on one page — today's measurements (beside the last ones), adherence and
 * notes, an optional change of plan, the next appointment — saved with «حفظ وإنهاء الجلسة», which records the visit and
 * closes the session together. A refused next appointment never loses the visit: it is said, to book from the file.
 */
export default function NutritionVisit({ session, subscription: s, last_measurement, current_plan, remaining, can_close_early }: Props) {
    const [measurement, setMeasurement] = useState<MeasurementValues>(emptyMeasurement());
    const [adherence, setAdherence] = useState<number | null>(null);
    const [notes, setNotes] = useState('');
    const [editPlan, setEditPlan] = useState(false);
    const [plan, setPlan] = useState<PlanForm>(current_plan ? planFrom(current_plan, session.starts_at.slice(0, 10)) : emptyPlan(session.starts_at.slice(0, 10)));
    const [nextAt, setNextAt] = useState('');
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const early = !session.started;

    const submit = () => {
        setBusy(true);
        const { measured_on: _ignored, ...values } = measurement;
        router.post(
            route('club.nutrition.visit.store', session.id),
            {
                measurement: values,
                adherence,
                notes,
                plan: editPlan ? plan : null,
                next_at: nextAt ? nextAt.replace('T', ' ') : null,
                reason: early ? reason : null,
            },
            { onError: setErrors, onFinish: () => setBusy(false) },
        );
    };

    return (
        <ClubLayout title={`جلسة ${s.member?.name ?? ''}`}>
            <PageHeader
                back={<BackLink href={route('club.nutrition.show', s.id)}>ملف التغذية</BackLink>}
                title={s.member?.name ?? '—'}
                subtitle={<>جلسة المتابعة · {dayName(session.starts_at.slice(0, 10))} · {time(session.starts_at)}</>}
            />

            {early && can_close_early && <Notice tone="amber" className="mb-4">لم يبدأ موعد الجلسة بعد: إنهاؤها الآن إغلاق مبكر يُسجَّل مع سببه.</Notice>}

            <div className="space-y-4">
                <Card>
                    <CardHeader title="قياسات اليوم" subtitle={last_measurement ? <>السابق بتاريخ <span className="num">{date(last_measurement.measured_on)}</span> ظاهر تحت كل خانة</> : 'اختيارية: اتركيها فارغة في متابعة بلا قياس'} />
                    <MeasurementForm value={measurement} onChange={setMeasurement} errors={errors} prefix="measurement." last={last_measurement} withDate={false} />
                </Card>

                <Card>
                    <CardHeader title="الالتزام والملاحظات" />
                    <Field label="الالتزام بالخطة منذ آخر زيارة" error={errors.adherence}>
                        <div className="flex gap-1.5">
                            {[1, 2, 3, 4, 5].map((n) => (
                                <button
                                    key={n}
                                    type="button"
                                    onClick={() => setAdherence(adherence === n ? null : n)}
                                    className={cn('size-11 rounded-[10px] border text-base font-semibold num', adherence === n ? 'border-brand bg-brand text-white' : 'border-line bg-white hover:bg-brand-50')}
                                    aria-pressed={adherence === n}
                                >
                                    {n}
                                </button>
                            ))}
                        </div>
                    </Field>
                    <Field label="ملاحظات الجلسة" error={errors.notes} className="mt-3">
                        <Textarea rows={4} maxLength={2000} value={notes} onChange={(e) => setNotes(e.target.value)} />
                    </Field>
                </Card>

                <Card>
                    <div className="flex items-center justify-between gap-2">
                        <CardHeader title="الخطة الغذائية" subtitle={current_plan ? <>الحالية: النسخة <span className="num">{current_plan.version}</span></> : 'لا خطة بعد'} />
                        <label className="flex shrink-0 items-center gap-2 text-sm">
                            {current_plan ? 'تعديل الخطة' : 'كتابة خطة'}
                            <Switch checked={editPlan} onChange={setEditPlan} label={current_plan ? 'تعديل الخطة' : 'كتابة خطة'} />
                        </label>
                    </div>
                    {editPlan && (
                        <div className="mt-3">
                            <PlanEditor value={plan} onChange={setPlan} errors={errors} prefix="plan." />
                        </div>
                    )}
                </Card>

                {remaining > 0 && (
                    <Card>
                        <CardHeader title="الموعد القادم" subtitle={`اختياري · المتبقي ${remaining} من جلسات الباقة`} />
                        <Field label="التاريخ والوقت" error={errors.next_at} className="max-w-xs">
                            <Input type="datetime-local" value={nextAt} onChange={(e) => setNextAt(e.target.value)} />
                        </Field>
                    </Card>
                )}

                {early && can_close_early && (
                    <Card>
                        <Field label="سبب الإنهاء قبل الموعد" error={errors.reason} required>
                            <Input value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} />
                        </Field>
                    </Card>
                )}

                {errors.error && <Notice tone="red">{errors.error}</Notice>}

                <div className="flex flex-wrap gap-2">
                    <Button size="lg" variant="success" loading={busy} onClick={submit} icon={<Check className="size-5" />}>حفظ وإنهاء الجلسة</Button>
                    <Button size="lg" variant="outline" href={route('club.nutrition.show', s.id)} icon={<NotebookPen className="size-5" />}>رجوع للملف</Button>
                </div>
            </div>
        </ClubLayout>
    );
}
