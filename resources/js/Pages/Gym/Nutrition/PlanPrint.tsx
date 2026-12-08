import { Head, usePage } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import PlanView from '@/Components/Gym/Nutrition/PlanView';
import type { Plan } from '@/Components/Gym/Nutrition/nutritionLabels';
import { Button } from '@/Components/ui';
import { useShared } from '@/hooks/useShared';
import { date } from '@/lib/format';

/**
 * A plan version, printed (#290): the club's own logo as the owner gave it (never stretched), the member, the
 * nutritionist and the date, then the plan. Through the browser's print, which also saves it as a PDF.
 */
export default function PlanPrint({ plan, member, member_no, author }: { plan: Plan; member: string | null; member_no: string | null; author: string | null }) {
    const { logo } = usePage<{ logo: string | null }>().props;
    const { tenant } = useShared();

    return (
        <div dir="rtl" className="min-h-screen bg-canvas print:bg-white">
            <Head title={`خطة ${member ?? ''} — النسخة ${plan.version}`} />
            <div className="no-print mx-auto flex max-w-[210mm] justify-end gap-2 px-4 pt-4">
                <Button variant="outline" onClick={() => window.history.length > 1 ? window.history.back() : window.close()}>رجوع</Button>
                <Button icon={<Printer className="size-4" />} onClick={() => window.print()}>طباعة</Button>
            </div>
            <article className="mx-auto my-4 max-w-[210mm] bg-white p-8 shadow-sm print:my-0 print:p-0 print:shadow-none">
                <header className="mb-6 flex items-start justify-between gap-6 border-b border-line pb-4">
                    <div>
                        <h1 className="text-xl font-semibold">الخطة الغذائية</h1>
                        <p className="mt-1 text-sm">{member}{member_no ? <span className="text-muted"> · <bdi className="num">{member_no}</bdi></span> : null}</p>
                        <p className="mt-0.5 text-xs text-muted">
                            {author ? `الأخصائية: ${author} · ` : ''}النسخة <span className="num">{plan.version}</span>
                            {plan.created_at ? <> · <span className="num">{date(plan.created_at.slice(0, 10))}</span></> : null}
                        </p>
                    </div>
                    {logo && <img src={logo} alt={tenant?.name ?? ''} className="h-16 w-auto max-w-[45%] object-contain" />}
                </header>
                <PlanView plan={plan} />
            </article>
        </div>
    );
}
