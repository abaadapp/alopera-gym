import { router } from '@inertiajs/react';
import { ClipboardPen, UserX } from 'lucide-react';
import { Button } from '@/Components/ui';
import { useCan } from '@/hooks/useShared';

/**
 * A nutrition follow-up's buttons (#290): «ابدئي الجلسة» opens the session page, which records the visit and closes
 * it; «غاب» closes it as before, with no visit. Before its time only whoever may close early opens it.
 */
export default function SessionActions({ id, started, canClose = true }: { id: number; started: boolean; canClose?: boolean }) {
    const can = useCan();
    if (!started && !can('pt.close_early')) {
        return <span className="self-center text-xs text-muted">تبدأ في موعدها</span>;
    }

    return (
        <>
            <Button size="sm" variant="success" href={route('club.nutrition.visit.create', id)} icon={<ClipboardPen className="size-3.5" />}>ابدئي الجلسة</Button>
            {canClose && started && (
                <Button size="sm" variant="outline" icon={<UserX className="size-3.5" />} onClick={() => router.post(route('club.pt.close', id), { status: 'no_show' }, { preserveScroll: true })}>
                    غابت
                </Button>
            )}
        </>
    );
}
