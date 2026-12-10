import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { Signed } from '@/Components/Gym/Nutrition/MeasurementsTab';
import { AreaChart, Button, EmptyState, Field, Input, Modal, Tabs, Textarea } from '@/Components/ui';
import { date } from '@/lib/format';
import { changeSince, MEASURES, type Measurement } from './trainingLabels';

const SERIES = [
    { key: 'weight_kg', label: 'الوزن', color: '#7c3aed' },
    { key: 'body_fat_pct', label: 'الدهون', color: '#d97706' },
    { key: 'waist_cm', label: 'الخصر', color: '#0891b2' },
    { key: 'pushups', label: 'الضغط', color: '#16a34a' },
    { key: 'plank_seconds', label: 'البلانك', color: '#db2777' },
    { key: 'cardio_minutes', label: 'الكارديو', color: '#2563eb' },
] as const;

/**
 * «القياسات والتقدم»: her measurements and fitness tests drawn over time, the change of each since the first one, and
 * every measurement with the change since the one before; a measurement is added here.
 */
export default function MeasurementsTab({ memberId, measurements, today }: { memberId: number; measurements: Measurement[]; today: string }) {
    const [adding, setAdding] = useState(false);
    const drawn = SERIES.filter((s) => measurements.filter((m) => m[s.key] !== null).length >= 2);
    const [series, setSeries] = useState<string>(drawn[0]?.key ?? 'weight_kg');
    const current = drawn.find((s) => s.key === series) ?? drawn[0];
    const shown = MEASURES.filter((m) => measurements.some((x) => x[m.key] !== null));
    const progress = shown.map((m) => {
        const values = measurements.filter((x) => x[m.key] !== null);
        return { ...m, first: values[0]?.[m.key] as number | undefined, last: values[values.length - 1]?.[m.key] as number | undefined, count: values.length };
    }).filter((p) => p.count >= 2);

    return (
        <div className="space-y-4">
            <div className="flex justify-end">
                <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setAdding(true)}>قياس جديد</Button>
            </div>

            {measurements.length === 0 ? (
                <EmptyState title="لا قياسات بعد" description="سجّلي قياساتها واختبارات اللياقة في أول جلسة، ثم كل فترة لتري تقدّمها." />
            ) : (
                <>
                    {progress.length > 0 && (
                        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                            {progress.map((p) => {
                                const change = changeSince(p.first, p.last);
                                return (
                                    <div key={p.key} className="rounded-[12px] border border-line p-3">
                                        <p className="text-xs text-muted">{p.label}</p>
                                        <p className="text-lg font-semibold num">{p.last} <span className="text-xs font-normal text-muted">{p.unit}</span></p>
                                        <p className="text-[11px] text-muted">منذ أول قياس {change ? <Signed value={change} unit={p.unit} /> : <span className="num">(0)</span>}</p>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                    {current && (
                        <div>
                            {drawn.length > 1 && <Tabs tabs={drawn.map((s) => ({ key: s.key, label: s.label }))} value={current.key} onChange={setSeries} className="mb-3" dense />}
                            <AreaChart
                                height={200}
                                color={current.color}
                                fit
                                valueLabel={(v) => String(v)}
                                data={measurements.filter((m) => m[current.key] !== null).map((m) => ({ label: date(m.measured_on), value: Number(m[current.key]) }))}
                            />
                        </div>
                    )}
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-max text-sm">
                            <thead>
                                <tr className="border-b border-line text-xs text-muted">
                                    <th className="px-2 py-2 text-start font-medium">التاريخ</th>
                                    {shown.map((m) => <th key={m.key} className="px-2 py-2 text-start font-medium">{m.label}{m.unit && <span className="font-normal"> ({m.unit})</span>}</th>)}
                                    <th className="px-2 py-2 text-start font-medium">كتلة الجسم</th>
                                    <th className="px-2 py-2 text-start font-medium">ملاحظة</th>
                                </tr>
                            </thead>
                            <tbody>
                                {[...measurements].reverse().map((m, i, rows) => {
                                    const prev = rows[i + 1];
                                    return (
                                        <tr key={m.id} className="border-b border-line last:border-0">
                                            <td className="px-2 py-2 num">{date(m.measured_on)}</td>
                                            {shown.map((f) => {
                                                const change = prev ? changeSince(prev[f.key] as number | null, m[f.key] as number | null) : null;
                                                return (
                                                    <td key={f.key} className="px-2 py-2">
                                                        <span className="num">{m[f.key] ?? '—'}</span>
                                                        {change !== null && change !== 0 && <span className="ms-2 inline-block text-xs text-muted"><Signed value={change} /></span>}
                                                    </td>
                                                );
                                            })}
                                            <td className="px-2 py-2 num">{m.bmi ?? '—'}</td>
                                            <td className="max-w-56 truncate px-2 py-2 text-xs text-muted" title={m.note ?? undefined}>{m.note}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </>
            )}

            {adding && <AddMeasurement memberId={memberId} last={measurements[measurements.length - 1] ?? null} today={today} onClose={() => setAdding(false)} />}
        </div>
    );
}

function AddMeasurement({ memberId, last, today, onClose }: { memberId: number; last: Measurement | null; today: string; onClose: () => void }) {
    const [value, setValue] = useState<Record<string, string>>(() => Object.fromEntries([...MEASURES.map((m) => [m.key, '']), ['measured_on', today], ['note', '']]));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const set = (key: string, v: string) => setValue((old) => ({ ...old, [key]: v }));

    const submit = () => {
        setBusy(true);
        router.post(route('club.training.measurements.store', memberId), value, {
            preserveScroll: true,
            onSuccess: onClose,
            onError: setErrors,
            onFinish: () => setBusy(false),
        });
    };
    const field = (m: (typeof MEASURES)[number]) => {
        const before = last?.[m.key];
        return (
            <Field key={m.key} label={`${m.label} (${m.unit})`} error={errors[m.key]} hint={before !== null && before !== undefined ? <>السابق: <span className="num">{before}</span></> : undefined}>
                <Input type="number" inputMode={m.step === '1' ? 'numeric' : 'decimal'} step={m.step ?? '0.1'} min="0" value={value[m.key] ?? ''} onChange={(e) => set(m.key, e.target.value)} />
            </Field>
        );
    };

    return (
        <Modal open onClose={onClose} size="large" title="قياس جديد" footer={<><Button loading={busy} onClick={submit}>حفظ القياس</Button><Button variant="outline" onClick={onClose}>إلغاء</Button></>}>
            <div className="space-y-4">
                <p className="text-xs text-muted">كل خانة اختيارية؛ اكتبي قياسًا أو نتيجة اختبار واحدة على الأقل.</p>
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <Field label="تاريخ القياس" error={errors.measured_on}>
                        <Input type="date" value={value.measured_on ?? ''} onChange={(e) => set('measured_on', e.target.value)} />
                    </Field>
                    {MEASURES.filter((m) => !m.test).map(field)}
                </div>
                <div>
                    <p className="mb-2 text-sm font-medium">اختبارات اللياقة</p>
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">{MEASURES.filter((m) => m.test).map(field)}</div>
                </div>
                <Field label="ملاحظة على القياس" error={errors.note}>
                    <Textarea rows={2} maxLength={2000} value={value.note ?? ''} onChange={(e) => set('note', e.target.value)} />
                </Field>
            </div>
        </Modal>
    );
}
