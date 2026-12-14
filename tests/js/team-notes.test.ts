import { describe, expect, it } from 'vitest';
import { emptyLocal, noteOrigin, openCount, pollIsFresh, sectionRows, tooShort, upsert, without, type TeamNote } from '@/lib/notes';

const note = (id: number, over: Partial<TeamNote> = {}): TeamNote => ({ id, section: 'reception', body: `مشكلة ${id}`, status: 'new', created_at: null, ...over });

describe('«ملاحظات الفريق»: the board as the server sent it plus what this page is still sending', () => {
    it('keeps open problems first in the order they came, then what is being added, and sinks the solved ones', () => {
        const notes = [note(1, { status: 'solved' }), note(2), note(3, { status: 'postponed' }), note(4, { section: 'training' }), note(5, { status: 'in_progress' })];
        const local = { ...emptyLocal(), pending: [{ key: 'k1', section: 'reception', body: 'جديدة من هنا' }] };

        const rows = sectionRows(notes, local, 'reception');
        expect(rows.map((r) => (r.kind === 'note' ? r.note.id : r.key))).toEqual([2, 3, 5, 'k1', 1]);
        expect(rows.at(-1)).toMatchObject({ kind: 'note', note: { id: 1 } });
        expect(sectionRows(notes, local, 'training').map((r) => (r.kind === 'note' ? r.note.id : r.key))).toEqual([4]);
    });

    it('counts what is still open, a problem being added included', () => {
        const notes = [note(1, { status: 'solved' }), note(2), note(3, { status: 'postponed' })];
        expect(openCount(notes, emptyLocal(), 'reception')).toBe(2);
        expect(openCount(notes, { ...emptyLocal(), pending: [{ key: 'k', section: 'reception', body: 'x' }] }, 'reception')).toBe(3);
        expect(openCount(notes, emptyLocal(), 'nutrition')).toBe(0);
    });

    it('shows a status or text change at once, and hides a deletion, until the server answers', () => {
        const notes = [note(1), note(2)];
        const local = { ...emptyLocal(), statuses: { 1: 'solved' as const }, bodies: { 2: 'نص جديد' }, deleting: [] as number[] };
        const rows = sectionRows(notes, local, 'reception');
        expect(rows.map((r) => (r.kind === 'note' ? [r.note.id, r.note.status, r.note.body] : null))).toEqual([[2, 'new', 'نص جديد'], [1, 'solved', 'مشكلة 1']]);
        expect(openCount(notes, local, 'reception')).toBe(1);

        expect(sectionRows(notes, { ...emptyLocal(), deleting: [1] }, 'reception').map((r) => (r.kind === 'note' ? r.note.id : r.key))).toEqual([2]);
    });

    it('puts a saved note in its place once, whether the answer or the poll brought it first', () => {
        const once = upsert([note(1), note(3)], note(2));
        expect(once.map((n) => n.id)).toEqual([1, 2, 3]);
        expect(upsert(once, note(2, { status: 'solved' })).map((n) => [n.id, n.status])).toEqual([[1, 'new'], [2, 'solved'], [3, 'new']]);
        expect(without(once, 2).map((n) => n.id)).toEqual([1, 3]);
    });

    it('applies a poll only when nothing was written while it was on its way', () => {
        expect(pollIsFresh({ startedAfter: 4, writes: 4, inFlight: 0 })).toBe(true);
        // A write finished meanwhile: the poll's list may predate it.
        expect(pollIsFresh({ startedAfter: 4, writes: 5, inFlight: 0 })).toBe(false);
        // A write still on its way: what the page shows is newer than the server's answer.
        expect(pollIsFresh({ startedAfter: 4, writes: 4, inFlight: 1 })).toBe(false);
    });
});

describe('«ملاحظات الفريق» open on the website (no sign-in)', () => {
    it('tells a manager where a problem came from: its author, or the public link', () => {
        expect(noteOrigin(note(1, { author: 'سارة', source: 'panel' }))).toBe('أضافتها سارة');
        expect(noteOrigin(note(2, { author: null, source: 'public' }))).toBe('أُضيفت من الرابط العام');
        expect(noteOrigin(note(3))).toBeNull();
    });

    it('asks for three characters at least, counted without the spaces around them', () => {
        expect(tooShort('  اب  ', 3)).toBe(true);
        expect(tooShort('ابت', 3)).toBe(false);
        expect(tooShort('👍👍', 3)).toBe(true);
    });
});
