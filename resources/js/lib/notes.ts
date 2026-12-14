/**
 * «ملاحظات الفريق» (/note): what the board shows is the server's list (brought by the page, then by its poll) with
 * what this page is still sending laid over it — a problem being added, a status or text being changed, a deletion —
 * so a change shows at once and goes back by itself if the server refuses it. A poll that set out before a write ended,
 * or while one is on its way, is dropped: its list may be older than what the page shows (the next one is not).
 */
export type NoteStatus = 'new' | 'in_progress' | 'solved' | 'postponed';

export interface TeamNote {
    id: number;
    section: string;
    body: string;
    status: NoteStatus;
    /** The panel only (the public link sends id, section, text and status). */
    created_at?: string | null;
    /** For those who manage the board only. */
    author?: string | null;
    status_by?: string | null;
    /** For those who manage the board only: the panel, or the public link on the website (no author). */
    source?: 'panel' | 'public';
}

export interface PendingNote {
    key: string;
    section: string;
    body: string;
}

export interface Local {
    pending: PendingNote[];
    statuses: Record<number, NoteStatus>;
    bodies: Record<number, string>;
    deleting: number[];
}

export type Row = { kind: 'note'; note: TeamNote } | { kind: 'pending'; key: string; body: string };

export const emptyLocal = (): Local => ({ pending: [], statuses: {}, bodies: {}, deleting: [] });

export const isOpen = (status: NoteStatus) => status !== 'solved';

/** The server's notes of one section with this page's changes on them, deletions left out. */
function shown(notes: TeamNote[], local: Local, section: string): TeamNote[] {
    return notes
        .filter((n) => n.section === section && !local.deleting.includes(n.id))
        .map((n) => ({ ...n, status: local.statuses[n.id] ?? n.status, body: local.bodies[n.id] ?? n.body }));
}

/** One section's rows: the open problems in the order they came, then those being added, then the solved ones. */
export function sectionRows(notes: TeamNote[], local: Local, section: string): Row[] {
    const mine = shown(notes, local, section).sort((a, b) => a.id - b.id);
    const row = (note: TeamNote): Row => ({ kind: 'note', note });
    return [
        ...mine.filter((n) => isOpen(n.status)).map(row),
        ...local.pending.filter((p) => p.section === section).map((p): Row => ({ kind: 'pending', key: p.key, body: p.body })),
        ...mine.filter((n) => !isOpen(n.status)).map(row),
    ];
}

/** «· 3 مفتوحة»: what is not solved yet, the problems being added included. */
export function openCount(notes: TeamNote[], local: Local, section: string): number {
    return shown(notes, local, section).filter((n) => isOpen(n.status)).length + local.pending.filter((p) => p.section === section).length;
}

/** The list with this note in it once (replaced if there), in id order. */
export function upsert(notes: TeamNote[], note: TeamNote): TeamNote[] {
    return [...notes.filter((n) => n.id !== note.id), note].sort((a, b) => a.id - b.id);
}

export function without(notes: TeamNote[], id: number): TeamNote[] {
    return notes.filter((n) => n.id !== id);
}

/** Under a manager's problem: who added it, or that it came from the public link (it has no author). */
export function noteOrigin(note: TeamNote): string | null {
    if (note.source === 'public') return 'أُضيفت من الرابط العام';
    return note.author ? `أضافتها ${note.author}` : null;
}

/** The public link takes a problem of a few characters at least, counted after the spaces around it. */
export function tooShort(body: string, min: number): boolean {
    return [...body.trim()].length < min;
}

/** A poll's answer is applied only if no write ended after it set out and none is on its way. */
export function pollIsFresh({ startedAfter, writes, inFlight }: { startedAfter: number; writes: number; inFlight: number }): boolean {
    return startedAfter === writes && inFlight === 0;
}

/** Notion's own status colours: grey, yellow, green, purple — a dot and a soft pill. */
export const STATUS_TONE: Record<NoteStatus, { pill: string; dot: string }> = {
    new: { pill: 'bg-[#e3e2e0] text-[#32302c]', dot: 'bg-[#91918e]' },
    in_progress: { pill: 'bg-[#fdecc8] text-[#402c1b]', dot: 'bg-[#cb912f]' },
    solved: { pill: 'bg-[#dbeddb] text-[#1c3829]', dot: 'bg-[#448361]' },
    postponed: { pill: 'bg-[#e8deee] text-[#412454]', dot: 'bg-[#9065b0]' },
};
