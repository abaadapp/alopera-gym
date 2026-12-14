import ClubLayout from '@/Layouts/ClubLayout';
import TeamNotesBoard, { type Option } from '@/Components/TeamNotesBoard';
import type { TeamNote } from '@/lib/notes';

interface Props {
    notes: TeamNote[];
    v: string;
    sections: Option[];
    statuses: Option[];
    canManage: boolean;
    maxLength: number;
}

/**
 * «ملاحظات الفريق» in the panel (/note on the panel's address): every staff member adds, edits a problem's text and
 * changes its status (owner's decision, 2026-12-13); whoever holds notes.manage also deletes, and sees who added a problem
 * and who changed it last (or that it was the public link). The same board is open to anyone on the website
 * (Pages/Site/TeamNotes), with everything but the deleting and the names.
 */
export default function Notes(props: Props) {
    const urls = {
        feed: route('club.team-notes.feed'),
        store: route('club.team-notes.store'),
        update: (id: number) => route('club.team-notes.update', id),
        destroy: props.canManage ? (id: number) => route('club.team-notes.destroy', id) : undefined,
    };

    return (
        <ClubLayout title="ملاحظات الفريق">
            <TeamNotesBoard
                {...props}
                urls={urls}
                intro="أضيفي المشكلة في قسمها، وتابعي حالتها هنا. اضغطي على المشكلة لتعديلها، وعلى الحالة لتغييرها. الصفحة تتحدّث وحدها."
            />
        </ClubLayout>
    );
}
