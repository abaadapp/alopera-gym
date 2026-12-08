import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { AreaChart, Button, EmptyState, Modal, Tabs } from '@/Components/ui';
import { date } from '@/lib/format';
import MeasurementForm, { emptyMeasurement, type MeasurementValues } from './MeasurementForm';
import { changeSince, MEASURES, type Measurement } from './nutritionLabels';

const SERIES = [
    { key: 'weight_kg', label: 'الوزن', color: '#7c3aed' },
    { key: 'body_fat_pct', label: 'الدهون', color: '#d97706' },
    { key: 'waist_cm', label: 'الخصر', color: '#0891b2' },
] as const;

/**
 * «القياسات» (#290): her progress drawn over time (weight, fat, waist), and every measurement with the change since
 * the one before; a measurement may be added here, outside a session.
 */
export default function MeasurementsTab({ memberId, measurements, writable, today }: { memberId: number; measurements: Measurement[]; writable: boolean; today: string }) {
    const [adding, setAdding] = useState(false);
    const drawn = SERIES.filter((s) => measurements.filter((m) => m[s.key] !== null).length >= 2);
    const [series, setSeries] = useState<string>(drawn[0]?.key ?? 'weight_kg');
    const current = drawn.find((s) => s.key === series) ?? drawn[0];
    const shown = MEASURES.filter((m) => measurements.some((x) => x[m.key] !== null));

    return (
        <div className="space-y-4">
            {writable && (
                <div className="flex justify-end">
                    <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setAdding(true)}>قياس جديد</Button>
                </div>
            )}

            {measurements.length === 0 ? (
                <EmptyState title="لا قياسات بعد" description="تُسجَّل القياسات في الجلسة، أو من هنا." />
            ) : (
                <>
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

/** A change with its sign, read left to right whatever the page's direction: (−2), (+0.5). */
export function Signed({ value, unit }: { value: number; unit?: string }) {
    return (
        <bdi dir="ltr" className="num">
            ({value > 0 ? '+' : '−'}{Math.abs(value)}{unit ? ` ${unit}` : ''})
        </bdi>
    );
}

function AddMeasurement({ memberId, last, today, onClose }: { memberId: number; last: Measurement | null; today: string; onClose: () => void }) {
    const [value, setValue] = useState<MeasurementValues>(emptyMeasurement(today));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const submit = () => {
        setBusy(true);
        router.post(route('club.nutrition.measurements.store', memberId), value, {
            preserveScroll: true,
            onSuccess: onClose,
            onError: setErrors,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Modal open onClose={onClose} title="قياس جديد" footer={<><Button loading={busy} onClick={submit}>حفظ القياس</Button><Button variant="outline" onClick={onClose}>إلغاء</Button></>}>
            <MeasurementForm value={value} onChange={setValue} errors={errors} last={last} />
        </Modal>
    );
}
