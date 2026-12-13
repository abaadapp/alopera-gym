import { Head, usePage } from '@inertiajs/react';
import TeamNotesBoard, { type Option } from '@/Components/TeamNotesBoard';
import type { TeamNote } from '@/lib/notes';
import type { SharedProps } from '@/types';

interface Props {
    notes: TeamNote[];
    v: string;
    sections: Option[];
    statuses: Option[];
    maxLength: number;
    minLength: number;
    urls: { feed: string; store: string };
    /** The panel's board, through the sign-in: where the managers change a status, edit or delete. */
    panelUrl: string;
    honeypot: string;
}

/**
 * «ملاحظات الفريق» open to anyone with the link, at the website's /note (owner's decision, 2026-12-12): the same board as
 * the panel's, on a bare page — view, and add a problem; the statuses as plain pills. Nothing else: no edit, no status
 * change, no delete, no names. Not indexed (the server sends noindex). A small link at the bottom takes the managers to
 * the panel's board.
 */
export default function TeamNotes(props: Props) {
    const tenant = usePage<SharedProps>().props.tenant;

    return (
        <div dir="rtl" className="min-h-screen bg-[#f7f7f5] px-3 py-5 sm:px-6 sm:py-10">
            <Head title="ملاحظات الفريق" />
            {tenant?.logo_url && (
                <div className="mx-auto mb-4 flex max-w-[920px] justify-center sm:mb-6">
                    {/* The club's own logo as it is: its height set, its width left to its proportions. */}
                    <img src={tenant.logo_url} alt={tenant.name} className="h-10 w-auto max-w-[60%] object-contain sm:h-12" />
                </div>
            )}

            <TeamNotesBoard
                {...props}
                canManage={false}
                intro="أضيفي المشكلة في قسمها، وتابعي حالتها هنا. الصفحة تتحدّث وحدها."
                footer={
                    <p className="mt-12 text-center text-[12px] text-[#b4b4b0]">
                        <a href={props.panelUrl} className="underline decoration-[#d9d9d6] underline-offset-4 hover:text-[#787774]">
                            للإدارة: تغيير الحالات
                        </a>
                    </p>
                }
            />
        </div>
    );
}
