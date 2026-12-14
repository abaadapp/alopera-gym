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
 * «ملاحظات الفريق» in the panel (/note on the panel's address): every staff member adds; whoever holds notes.manage
 * edits, changes a status and deletes, and sees who added a problem (or that it came from the public link). The same
 * board is open to anyone on the website (Pages/Site/TeamNotes): view and add only.
 */
export default function Notes(props: Props) {
    const urls = {
        feed: route('club.team-notes.feed'),
        store: route('club.team-notes.store'),
        update: (id: number) => route('club.team-notes.update', id),
        destroy: (id: number) => route('club.team-notes.destroy', id),
    };

    return (
        <ClubLayout title="ملاحظات الفريق">
            <TeamNotesBoard
                {...props}
                urls={urls}
                intro={
                    <>
                        أضيفي المشكلة في قسمها، وتابعي حالتها هنا. الصفحة تتحدّث وحدها.
                        {props.canManage && ' اضغطي على المشكلة لتعديلها، وعلى الحالة لتغييرها.'}
                    </>
                }
            />
        </ClubLayout>
    );
}
