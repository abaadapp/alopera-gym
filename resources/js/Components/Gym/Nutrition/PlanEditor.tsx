import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { Button, Field, Input, Textarea } from '@/Components/ui';
import type { Meal, PlanForm } from './nutritionLabels';

const TARGETS: { key: 'calories' | 'protein_g' | 'carbs_g' | 'fat_g' | 'water_liters'; label: string; step?: string }[] = [
    { key: 'calories', label: 'السعرات' },
    { key: 'protein_g', label: 'البروتين (جم)' },
    { key: 'carbs_g', label: 'الكارب (جم)' },
    { key: 'fat_g', label: 'الدهون (جم)' },
    { key: 'water_liters', label: 'الماء (لتر)', step: '0.5' },
];

/**
 * The plan as the nutritionist writes it (#290): the day's targets, the meals in order (a name, an optional time, one
 * option per line), the instructions and the start date. Saved, it becomes a new version; `prefix` names its fields
 * inside a larger form (the visit's «plan.»), for the server's errors.
 */
export default function PlanEditor({ value, onChange, errors, prefix = '' }: { value: PlanForm; onChange: (v: PlanForm) => void; errors: Record<string, string | undefined>; prefix?: string }) {
    const set = <K extends keyof PlanForm>(key: K, v: PlanForm[K]) => onChange({ ...value, [key]: v });
    const setMeal = (i: number, meal: Partial<Meal>) => set('meals', value.meals.map((m, j) => (j === i ? { ...m, ...meal } : m)));
    const move = (i: number, by: number) => {
        const meals = [...value.meals];
        const [m] = meals.splice(i, 1);
        meals.splice(i + by, 0, m);
        set('meals', meals);
    };
    const err = (key: string) => errors[prefix + key];

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                {TARGETS.map((t) => (
                    <Field key={t.key} label={t.label} error={err(t.key)}>
                        <Input type="number" inputMode="decimal" step={t.step ?? '1'} min="0" value={value[t.key]} onChange={(e) => set(t.key, e.target.value)} />
                    </Field>
                ))}
                <Field label="تاريخ بدء الخطة" error={err('starts_on')}>
                    <Input type="date" value={value.starts_on} onChange={(e) => set('starts_on', e.target.value)} />
                </Field>
            </div>

            <div className="space-y-3">
                {value.meals.map((meal, i) => (
                    <div key={i} className="rounded-[12px] border border-line p-3">
                        <div className="flex flex-wrap items-end gap-2">
                            <Field label={`الوجبة ${i + 1}`} error={err(`meals.${i}.name`)} className="min-w-40 flex-1">
                                <Input value={meal.name} maxLength={60} onChange={(e) => setMeal(i, { name: e.target.value })} />
                            </Field>
                            <Field label="الوقت" error={err(`meals.${i}.time`)} className="w-32">
                                <Input type="time" value={meal.time ?? ''} onChange={(e) => setMeal(i, { time: e.target.value || null })} />
                            </Field>
                            <div className="flex gap-1 pb-0.5">
                                <Button type="button" size="sm" variant="ghost" aria-label="لأعلى" disabled={i === 0} onClick={() => move(i, -1)} icon={<ArrowUp className="size-4" />} />
                                <Button type="button" size="sm" variant="ghost" aria-label="لأسفل" disabled={i === value.meals.length - 1} onClick={() => move(i, 1)} icon={<ArrowDown className="size-4" />} />
                                <Button type="button" size="sm" variant="ghost" aria-label="حذف الوجبة" disabled={value.meals.length === 1} onClick={() => set('meals', value.meals.filter((_, j) => j !== i))} icon={<Trash2 className="size-4" />} />
                            </div>
                        </div>
                        <Field label="الخيارات (سطر لكل خيار)" error={err(`meals.${i}.options`)} className="mt-2">
                            <Textarea rows={Math.max(2, meal.options.length)} value={meal.options.join('\n')} onChange={(e) => setMeal(i, { options: e.target.value.split('\n').slice(0, 10) })} />
                        </Field>
                    </div>
                ))}
                {err('meals') && <p className="text-xs text-red-600">{err('meals')}</p>}
                {value.meals.length < 10 && (
                    <Button type="button" size="sm" variant="outline" icon={<Plus className="size-4" />} onClick={() => set('meals', [...value.meals, { name: '', time: null, options: [''] }])}>
                        وجبة
                    </Button>
                )}
            </div>

            <Field label="تعليمات عامة" error={err('instructions')}>
                <Textarea rows={3} maxLength={2000} value={value.instructions} onChange={(e) => set('instructions', e.target.value)} />
            </Field>
        </div>
    );
}
