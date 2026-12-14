/**
 * «ملاحظات الفريق» (/note): what the board shows is the server's list (brought by the page, then by its poll) with
 * what this page is still sending laid over it — a problem being added, a status or text being changed, a deletion —
 * so a change shows at once and goes back by itself if the server refuses it. A poll that set out before a write ended,
 * or while one is on its way, is dropped: its list may be older than what the page shows (the next one is not).
 *
 * Everyone edits a problem and changes its status (owner's decision, 2026-12-13). Each change carries the revision the
 * page last saw of that note; if someone else saved first, the server refuses it (409) with the latest row, which the
 * page shows at once with a word saying so — nobody overwrites another unknowingly.
 */
export type NoteStatus = 'new' | 'in_progress' | 'solved' | 'postponed';

export interface TeamNote {
    id: number;
    section: string;
    body: string;
    status: NoteStatus;
    /** Grows with every change; a change is sent from it (both boards send it). */
    revision?: number;
    /** The panel only (the public link sends id, section, text, status and revision). */
    created_at?: string | null;
    /** For those who manage the board only. */
    author?: string | null;
    status_by?: string | null;
    /** For those who manage the board only: the panel, or the public link on the website (no author). */
    source?: 'panel' | 'public';
    /** For those who manage the board only: who changed it last — a staff member, or the public link (no name). */
    last_source?: 'panel' | 'public' | null;
    last_by?: string | null;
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

/** Under a manager's problem: who changed it last, when anyone has. */
export function lastChange(note: TeamNote): string | null {
    if (note.last_source === 'public') return 'آخر تعديل من الرابط العام';
    return note.last_source === 'panel' && note.last_by ? `آخر تعديل: ${note.last_by}` : null;
}

/** The newest revision this page has seen of each note (from its list, its poll, its own answers). */
export type Revisions = Record<number, number>;

/** The book with these notes' revisions in it; a revision only grows, so an older list never takes one back. */
export function rememberRevisions(book: Revisions, notes: TeamNote[]): Revisions {
    const next = { ...book };
    for (const n of notes) next[n.id] = Math.max(next[n.id] ?? 0, n.revision ?? 1);
    return next;
}

/** The revision a change of this note is sent from. */
export function revisionFor(book: Revisions, note: TeamNote): number {
    return Math.max(book[note.id] ?? 0, note.revision ?? 1);
}

export type WriteOutcome = 'saved' | 'stale' | 'gone' | 'refused';

/** The server's answer to a change: saved; someone changed it first (409, with the latest row); deleted; or refused. */
export function writeOutcome(status: number | null): WriteOutcome {
    if (status !== null && status >= 200 && status < 300) return 'saved';
    if (status === 409) return 'stale';
    if (status === 404) return 'gone';
    return 'refused';
}

/** What a refused-as-stale change says: the server's words, and the text she typed so it is not lost. */
export function staleNotice(server: string | undefined, typed?: string): string {
    const words = server || 'غيّر أحدٌ هذه المشكلة قبل قليل، فلم يُحفظ تغييرك. هذه آخر نسخة منها.';
    return typed ? `${words} ما كتبتِه: «${typed}»` : words;
}

/** The overlay without this note's value, if it is still the one this change put there (a later change keeps its own). */
export function dropIfSame<T>(map: Record<number, T>, id: number, value: T): Record<number, T> {
    if (map[id] !== value) return map;
    const next = { ...map };
    delete next[id];
    return next;
}

/** A note's own address: the panel's route, or the public page's template (…/note/__id__). */
export function noteUrl(url: string | ((id: number) => string), id: number): string {
    return typeof url === 'function' ? url(id) : url.replace('__id__', String(id));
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
