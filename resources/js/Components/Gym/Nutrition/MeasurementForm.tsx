import { Field, Input, Textarea } from '@/Components/ui';
import { MEASURES, type Measurement } from './nutritionLabels';

export type MeasurementValues = Record<string, string>;

export function emptyMeasurement(today = ''): MeasurementValues {
    return Object.fromEntries([...MEASURES.map((m) => [m.key, '']), ['measured_on', today], ['note', '']]);
}

/**
 * The measurement fields (#290), each optional (one at least, the server says so); the last measurement beside each
 * for comparison. Used by «قياس جديد» and by the session page ($prefix «measurement.» for its errors).
 */
export default function MeasurementForm({ value, onChange, errors, prefix = '', last, withDate = true }: {
    value: MeasurementValues;
    onChange: (v: MeasurementValues) => void;
    errors: Record<string, string | undefined>;
    prefix?: string;
    last?: Measurement | null;
    withDate?: boolean;
}) {
    const set = (key: string, v: string) => onChange({ ...value, [key]: v });

    return (
        <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                {withDate && (
                    <Field label="تاريخ القياس" error={errors[prefix + 'measured_on']}>
                        <Input type="date" value={value.measured_on ?? ''} onChange={(e) => set('measured_on', e.target.value)} />
                    </Field>
                )}
                {MEASURES.map((m) => {
                    const before = last?.[m.key];
                    return (
                        <Field
                            key={m.key}
                            label={`${m.label}${m.unit ? ` (${m.unit})` : ''}`}
                            error={errors[prefix + m.key]}
                            hint={before !== null && before !== undefined ? <>السابق: <span className="num">{before}</span></> : undefined}
                        >
                            <Input type="number" inputMode="decimal" step="0.1" min="0" value={value[m.key] ?? ''} onChange={(e) => set(m.key, e.target.value)} />
                        </Field>
                    );
                })}
            </div>
            <Field label="ملاحظة على القياس" error={errors[prefix + 'note']}>
                <Textarea rows={2} maxLength={2000} value={value.note ?? ''} onChange={(e) => set('note', e.target.value)} />
            </Field>
        </div>
    );
}
