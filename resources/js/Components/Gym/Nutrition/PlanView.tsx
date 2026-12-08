import { date, number, time } from '@/lib/format';
import type { Plan } from './nutritionLabels';

const TARGETS: { key: keyof Plan; label: string; unit: string }[] = [
    { key: 'calories', label: 'السعرات', unit: 'سعرة' },
    { key: 'protein_g', label: 'البروتين', unit: 'جم' },
    { key: 'carbs_g', label: 'الكارب', unit: 'جم' },
    { key: 'fat_g', label: 'الدهون', unit: 'جم' },
    { key: 'water_liters', label: 'الماء', unit: 'لتر' },
];

/** A plan version as it reads (the file's plan tab and the printed page). */
export default function PlanView({ plan }: { plan: Plan }) {
    const targets = TARGETS.filter((t) => plan[t.key] !== null && plan[t.key] !== undefined);

    return (
        <div className="space-y-4">
            {plan.starts_on && <p className="text-sm text-muted">تبدأ من <span className="num">{date(plan.starts_on)}</span></p>}
            {targets.length > 0 && (
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                    {targets.map((t) => (
                        <div key={t.key} className="rounded-[12px] border border-line p-3 text-center">
                            <p className="text-xs text-muted">{t.label}</p>
                            <p className="text-lg font-semibold num">{number(Number(plan[t.key]), t.key === 'water_liters' ? 1 : 0)}</p>
                            <p className="text-[11px] text-muted">{t.unit}</p>
                        </div>
                    ))}
                </div>
            )}
            <ol className="space-y-2">
                {plan.meals.map((meal, i) => (
                    <li key={i} className="rounded-[12px] border border-line p-3 break-inside-avoid">
                        <p className="font-medium">
                            {meal.name || `الوجبة ${i + 1}`}
                            {meal.time && <span className="text-sm font-normal text-muted"> · <bdi className="num">{time(`2000-01-01 ${meal.time}`)}</bdi></span>}
                        </p>
                        {meal.options.length > 0 && (
                            <ul className="mt-1 list-disc space-y-0.5 ps-5 text-sm">
                                {meal.options.map((o, j) => <li key={j}>{o}</li>)}
                            </ul>
                        )}
                    </li>
                ))}
            </ol>
            {plan.instructions && (
                <div className="rounded-[12px] bg-canvas p-3">
                    <p className="mb-1 text-sm font-medium">التعليمات</p>
                    <p className="whitespace-pre-line text-sm">{plan.instructions}</p>
                </div>
            )}
        </div>
    );
}
