import { CalendarClock, Dumbbell, LineChart } from 'lucide-react';
import PortalLayout from '@/Layouts/PortalLayout';
import type { SiteInfo } from '@/Layouts/SiteLayout';
import { AreaChart } from '@/Components/ui';
import { date, dayName, time } from '@/lib/format';
import { useT } from '@/lib/i18n';

type Exercise = { name: string; sets: number | null; reps: string | null; weight: string | null; rest?: string | null; notes: string | null };
type Day = { name: string; focus: string | null; exercises: Exercise[] };
type Program = { version: number; title: string | null; days: Day[]; instructions: string | null; starts_on: string | null; ends_on: string | null };
type Row = {
    measured_on: string;
    weight_kg: number | null; body_fat_pct: number | null; muscle_kg: number | null; chest_cm: number | null; waist_cm: number | null; hip_cm: number | null;
    arm_cm: number | null; thigh_cm: number | null; resting_hr: number | null; pushups: number | null; plank_seconds: number | null; squats: number | null; cardio_minutes: number | null;
};

const COLUMNS: { key: keyof Row; label: string }[] = [
    { key: 'weight_kg', label: 'الوزن (كجم)' },
    { key: 'body_fat_pct', label: 'الدهون (%)' },
    { key: 'muscle_kg', label: 'العضل (كجم)' },
    { key: 'chest_cm', label: 'الصدر (سم)' },
    { key: 'waist_cm', label: 'الخصر (سم)' },
    { key: 'hip_cm', label: 'الورك (سم)' },
    { key: 'arm_cm', label: 'الذراع (سم)' },
    { key: 'thigh_cm', label: 'الفخذ (سم)' },
    { key: 'resting_hr', label: 'نبض الراحة' },
    { key: 'pushups', label: 'الضغط' },
    { key: 'plank_seconds', label: 'البلانك (ث)' },
    { key: 'squats', label: 'السكوات' },
    { key: 'cardio_minutes', label: 'الكارديو (د)' },
];

/**
 * «برنامجي التدريبي»: the program her trainer wrote (as written, in her words), her measurements and fitness tests
 * with her weight drawn over time, and her next session. The trainer's notes, the health file and the session log stay
 * in the club.
 */
export default function PortalTraining({ site, seo, program, measurements, next_session }: { site: SiteInfo; seo: { title: string }; program: Program | null; measurements: Row[]; next_session: { starts_at: string; trainer: string | null } | null }) {
    const t = useT();
    const weights = measurements.filter((m) => m.weight_kg !== null);
    const columns = COLUMNS.filter((c) => measurements.some((m) => m[c.key] !== null));

    return (
        <PortalLayout site={site} title={seo.title}>
            <div className="space-y-6">
                {next_session && (
                    <section className="flex items-center gap-3 rounded-2xl border border-line bg-white p-4">
                        <CalendarClock className="size-6 shrink-0 text-brand" />
                        <div>
                            <p className="text-sm text-muted">{t('جلسة التدريب القادمة')}</p>
                            <p className="font-medium">
                                {dayName(next_session.starts_at.slice(0, 10))} · <bdi className="num">{time(next_session.starts_at)}</bdi>
                                {next_session.trainer ? <span className="text-muted"> · {next_session.trainer}</span> : null}
                            </p>
                        </div>
                    </section>
                )}

                <section className="rounded-2xl border border-line bg-white p-5">
                    <h2 className="mb-1 flex items-center gap-2 font-display text-lg font-semibold"><Dumbbell className="size-5 text-brand" /> {t('برنامجي التدريبي')}</h2>
                    {program ? (
                        <>
                            {program.title && <p className="font-medium">{program.title}</p>}
                            {program.starts_on && <p className="mb-4 text-sm text-muted">{t('يبدأ من')} <bdi className="num">{date(program.starts_on)}</bdi></p>}
                            <ol className="grid gap-3 md:grid-cols-2">
                                {program.days.map((day, i) => (
                                    <li key={i} className="rounded-xl border border-line p-3">
                                        <p className="font-medium">{day.name}{day.focus && <span className="text-sm font-normal text-muted"> · {day.focus}</span>}</p>
                                        <ol className="mt-2 space-y-1.5 text-sm">
                                            {day.exercises.map((e, j) => (
                                                <li key={j} className="flex flex-wrap justify-between gap-x-3 border-t border-line pt-1.5 first:border-0 first:pt-0">
                                                    <span>{e.name}</span>
                                                    <bdi className="num text-xs text-muted" dir="ltr">{[e.sets && e.reps ? `${e.sets} × ${e.reps}` : e.sets ?? e.reps, e.weight, e.rest].filter(Boolean).join(' · ')}</bdi>
                                                    {e.notes && <span className="w-full text-xs text-muted">{e.notes}</span>}
                                                </li>
                                            ))}
                                        </ol>
                                    </li>
                                ))}
                            </ol>
                            {program.instructions && (
                                <div className="mt-4 rounded-xl bg-canvas p-3">
                                    <p className="mb-1 text-sm font-medium">{t('التعليمات')}</p>
                                    <p className="whitespace-pre-line text-sm">{program.instructions}</p>
                                </div>
                            )}
                        </>
                    ) : (
                        <p className="text-sm text-muted">{t('يكتب مدربك برنامجك بعد أول جلسة، ويظهر هنا.')}</p>
                    )}
                </section>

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
