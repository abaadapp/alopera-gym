import { Apple, CalendarClock, LineChart } from 'lucide-react';
import PortalLayout from '@/Layouts/PortalLayout';
import type { SiteInfo } from '@/Layouts/SiteLayout';
import { AreaChart } from '@/Components/ui';
import { date, dayName, number, time } from '@/lib/format';
import { useT } from '@/lib/i18n';

type Meal = { name: string; time: string | null; options: string[] };
type Plan = { version: number; calories: number | null; protein_g: number | null; carbs_g: number | null; fat_g: number | null; water_liters: number | null; meals: Meal[]; instructions: string | null; starts_on: string | null };
type Row = { measured_on: string; weight_kg: number | null; body_fat_pct: number | null; muscle_kg: number | null; waist_cm: number | null; hip_cm: number | null; bmi: number | null };

const TARGETS: { key: keyof Plan; label: string; unit: string }[] = [
    { key: 'calories', label: 'السعرات', unit: 'سعرة' },
    { key: 'protein_g', label: 'البروتين', unit: 'جم' },
    { key: 'carbs_g', label: 'الكارب', unit: 'جم' },
    { key: 'fat_g', label: 'الدهون', unit: 'جم' },
    { key: 'water_liters', label: 'الماء', unit: 'لتر' },
];

const COLUMNS: { key: keyof Row; label: string }[] = [
    { key: 'weight_kg', label: 'الوزن (كجم)' },
    { key: 'body_fat_pct', label: 'الدهون (%)' },
    { key: 'muscle_kg', label: 'العضل (كجم)' },
    { key: 'waist_cm', label: 'الخصر (سم)' },
    { key: 'hip_cm', label: 'الورك (سم)' },
    { key: 'bmi', label: 'مؤشر كتلة الجسم' },
];

/**
 * «تغذيتي» (#290): the plan her nutritionist wrote (as written, in her words), her measurements with her weight drawn
 * over time, and her next follow-up. The nutritionist's notes and the assessment stay in the club.
 */
export default function PortalNutrition({ site, seo, plan, measurements, next_session }: { site: SiteInfo; seo: { title: string }; plan: Plan | null; measurements: Row[]; next_session: { starts_at: string; nutritionist: string | null } | null }) {
    const t = useT();
    const weights = measurements.filter((m) => m.weight_kg !== null);
    const columns = COLUMNS.filter((c) => measurements.some((m) => m[c.key] !== null));
    const targets = plan ? TARGETS.filter((x) => plan[x.key] !== null) : [];

    return (
        <PortalLayout site={site} title={seo.title}>
            <div className="space-y-6">
                {next_session && (
                    <section className="flex items-center gap-3 rounded-2xl border border-line bg-white p-4">
                        <CalendarClock className="size-6 shrink-0 text-brand" />
                        <div>
                            <p className="text-sm text-muted">{t('موعد المتابعة القادم')}</p>
                            <p className="font-medium">
                                {dayName(next_session.starts_at.slice(0, 10))} · <bdi className="num">{time(next_session.starts_at)}</bdi>
                                {next_session.nutritionist ? <span className="text-muted"> · {next_session.nutritionist}</span> : null}
                            </p>
                        </div>
                    </section>
                )}

                {plan && (
                    <section className="rounded-2xl border border-line bg-white p-5">
                        <h2 className="mb-1 flex items-center gap-2 font-display text-lg font-semibold"><Apple className="size-5 text-brand" /> {t('خطتي الغذائية')}</h2>
                        {plan.starts_on && <p className="mb-4 text-sm text-muted">{t('تبدأ من')} <bdi className="num">{date(plan.starts_on)}</bdi></p>}
                        {targets.length > 0 && (
                            <div className="mb-4 grid grid-cols-2 gap-2 sm:grid-cols-5">
                                {targets.map((x) => (
                                    <div key={x.key} className="rounded-xl bg-brand-50/60 p-3 text-center">
                                        <p className="text-xs text-muted">{t(x.label)}</p>
                                        <p className="text-lg font-semibold num">{number(Number(plan[x.key]), x.key === 'water_liters' ? 1 : 0)}</p>
                                        <p className="text-[11px] text-muted">{t(x.unit)}</p>
                                    </div>
                                ))}
                            </div>
                        )}
                        <ol className="space-y-2">
                            {plan.meals.map((meal, i) => (
                                <li key={i} className="rounded-xl border border-line p-3">
                                    <p className="font-medium">
                                        {meal.name}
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
                            <div className="mt-4 rounded-xl bg-canvas p-3">
                                <p className="mb-1 text-sm font-medium">{t('التعليمات')}</p>
                                <p className="whitespace-pre-line text-sm">{plan.instructions}</p>
                            </div>
                        )}
                    </section>
                )}

                {measurements.length > 0 && (
                    <section className="rounded-2xl border border-line bg-white p-5">
                        <h2 className="mb-4 flex items-center gap-2 font-display text-lg font-semibold"><LineChart className="size-5 text-brand" /> {t('تقدّمي')}</h2>
                        {weights.length >= 2 && (
                            <AreaChart fit height={200} hint={t('مرّري على الرسم لقراءة كل قياس')} valueLabel={(v) => `${v} ${t('كجم')}`} data={weights.map((m) => ({ label: date(m.measured_on), value: Number(m.weight_kg) }))} />
                        )}
                        <div className="mt-4 overflow-x-auto">
                            <table className="w-full min-w-max text-sm">
                                <thead>
                                    <tr className="border-b border-line text-xs text-muted">
                                        <th className="px-2 py-2 text-start font-medium">{t('التاريخ')}</th>
                                        {columns.map((c) => <th key={c.key} className="px-2 py-2 text-start font-medium">{t(c.label)}</th>)}
                                    </tr>
                                </thead>
                                <tbody>
                                    {[...measurements].reverse().map((m, i) => (
                                        <tr key={i} className="border-b border-line last:border-0">
                                            <td className="px-2 py-2"><bdi className="num">{date(m.measured_on)}</bdi></td>
                                            {columns.map((c) => <td key={c.key} className="px-2 py-2 num">{m[c.key] ?? '—'}</td>)}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                )}
            </div>
        </PortalLayout>
    );
}
