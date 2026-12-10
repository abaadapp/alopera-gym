import { Head, usePage } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import ProgramView from '@/Components/Gym/Training/ProgramView';
import type { Program } from '@/Components/Gym/Training/trainingLabels';
import { Button } from '@/Components/ui';
import { useShared } from '@/hooks/useShared';
import { date } from '@/lib/format';

/**
 * A training program version, printed: the club's own logo as the owner gave it (never stretched), the member, the
 * trainer and the date, then the program. Through the browser's print, which also saves it as a PDF.
 */
export default function ProgramPrint({ program, member, member_no, author }: { program: Program; member: string | null; member_no: string | null; author: string | null }) {
    const { logo } = usePage<{ logo: string | null }>().props;
    const { tenant } = useShared();

    return (
        <div dir="rtl" className="min-h-screen bg-canvas print:bg-white">
            <Head title={`برنامج ${member ?? ''} — النسخة ${program.version}`} />
            <div className="no-print mx-auto flex max-w-[210mm] justify-end gap-2 px-4 pt-4">
                <Button variant="outline" onClick={() => window.history.length > 1 ? window.history.back() : window.close()}>رجوع</Button>
                <Button icon={<Printer className="size-4" />} onClick={() => window.print()}>طباعة</Button>
            </div>
            <article className="mx-auto my-4 max-w-[210mm] bg-white p-8 shadow-sm print:my-0 print:p-0 print:shadow-none">
                <header className="mb-6 flex items-start justify-between gap-6 border-b border-line pb-4">
                    <div>
                        <h1 className="text-xl font-semibold">البرنامج التدريبي</h1>
                        <p className="mt-1 text-sm">{member}{member_no ? <span className="text-muted"> · <bdi className="num">{member_no}</bdi></span> : null}</p>
                        <p className="mt-0.5 text-xs text-muted">
                            {author ? `المدربة: ${author} · ` : ''}النسخة <span className="num">{program.version}</span>
                            {program.created_at ? <> · <span className="num">{date(program.created_at.slice(0, 10))}</span></> : null}
                        </p>
                    </div>
                    {logo && <img src={logo} alt={tenant?.name ?? ''} className="h-16 w-auto max-w-[45%] object-contain" />}
                </header>
                <ProgramView program={program} />
            </article>
        </div>
    );
}
