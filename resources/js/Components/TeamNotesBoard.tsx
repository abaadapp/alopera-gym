import { useCallback, useEffect, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { ChevronDown, CircleDot, Loader2, Plus, Trash2, Type } from 'lucide-react';
import { Button, Modal } from '@/Components/ui';
import { Dropdown, DropdownItem, DropdownSeparator } from '@/Components/ui/Dropdown';
import { cn } from '@/lib/cn';
import { xsrf } from '@/lib/http';
import {
    dropIfSame,
    emptyLocal,
    isOpen,
    lastChange,
    noteOrigin,
    noteUrl,
    openCount,
    pollIsFresh,
    rememberRevisions,
    revisionFor,
    sectionRows,
    staleNotice,
    STATUS_TONE,
    tooShort,
    upsert,
    without,
    writeOutcome,
    type Local,
    type NoteStatus,
    type Revisions,
    type TeamNote,
    type WriteOutcome,
} from '@/lib/notes';

export interface Option {
    key: string;
    label: string;
}

export interface BoardUrls {
    feed: string;
    store: string;
    /** A note's own address for a change of its text or status: the panel's route, or the public page's …/note/__id__. */
    update?: string | ((id: number) => string);
    /** The panel only (notes.manage): a note's own address for a deletion. */
    destroy?: (id: number) => string;
}

export interface BoardProps {
    notes: TeamNote[];
    v: string;
    sections: Option[];
    statuses: Option[];
    /** The panel's notes.manage: deleting, and who added and who last changed a problem. Everyone edits and changes a status. */
    canManage: boolean;
    maxLength: number;
    /** The public link asks for a few characters at least (the panel takes any non-empty text). */
    minLength?: number;
    urls: BoardUrls;
    /** The public link's hidden field, sent empty by a person (a robot filling every field fills it). */
    honeypot?: string;
    /** The line under the title. */
    intro: ReactNode;
    /** Below the board (the public link's discreet way to the panel). */
    footer?: ReactNode;
}

/** Every few seconds while the page is in view; at once when it comes back into view. */
const POLL_MS = 5000;

const headers = () => ({ Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() });

/** The server's reason in words: its first validation message, or what the status means here. */
async function reason(res: Response): Promise<string> {
    if (res.status === 419 || res.status === 401) return 'انتهت الجلسة. أعيدي تحميل الصفحة ثم حاولي مرة أخرى.';
    if (res.status === 429) return 'طلبات كثيرة في وقت قصير. انتظري قليلًا ثم أعيدي المحاولة.';
    if (res.status === 403) return 'هذا الإجراء ليس من صلاحياتك.';
    if (res.status === 404) return 'هذه الملاحظة لم تعد موجودة.';
    try {
        const body = await res.json();
        const first = body?.errors ? (Object.values(body.errors)[0] as string[] | undefined)?.[0] : undefined;
        if (first) return first;
    } catch {
        // not JSON
    }
    return 'تعذّر الحفظ. تحققي من الاتصال وأعيدي المحاولة.';
}

/**
 * «ملاحظات الفريق»: the team's problems in four sections, each a two-column table — the problem and its status — in
 * Notion's manner. Shared by the panel's board (Pages/Gym/Notes, /note on the panel) and the public one
 * (Pages/Site/TeamNotes, /note on the website, no sign-in). Anyone adds a problem from the «+ إضافة» row (Enter saves,
 * Escape closes), edits a problem's text by clicking it and changes its status from its pill (owner's decision,
 * 2026-12-13); whoever manages the board (the panel, notes.manage) also deletes from the pill's menu and sees who added
 * and who last changed a problem. Each change is sent from the revision this page last saw of the note, one change of a
 * note at a time; if someone else saved first, the server's latest row is shown at once with a word saying so. The board
 * asks the server every few seconds whether anything changed (only while the page is in view) and keeps whatever is being
 * typed: the add rows and the text being edited are this page's own. Every text is shown as text, never as HTML.
 */
export default function TeamNotesBoard(props: BoardProps) {
    const { sections, statuses, canManage, maxLength, minLength, urls, honeypot, intro, footer } = props;
    const [notes, setNotes] = useState<TeamNote[]>(props.notes);
    const [local, setLocal] = useState<Local>(emptyLocal);
    const [online, setOnline] = useState(true);
    const [expired, setExpired] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [confirming, setConfirming] = useState<TeamNote | null>(null);

    const version = useRef(props.v);
    const writes = useRef(0);
    const inFlight = useRef(0);
    const trap = useRef<HTMLInputElement>(null);
    // The newest revision seen of each note, and each note's changes one after the other (each from the last's answer).
    const revisions = useRef<Revisions>(rememberRevisions({}, props.notes));
    const chains = useRef<Record<number, Promise<unknown>>>({});
    const editable = urls.update !== undefined;

    // ─── Live: the feed, every few seconds while the page is in view ───
    const poll = useCallback(async () => {
        const startedAfter = writes.current;
        try {
            const res = await fetch(`${urls.feed}?v=${encodeURIComponent(version.current)}`, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (res.status === 401 || res.status === 419) return setExpired(true);
            if (!res.ok) return setOnline(false);
            const body: { v: string; changed: boolean; notes?: TeamNote[] } = await res.json();
            setOnline(true);
            if (!pollIsFresh({ startedAfter, writes: writes.current, inFlight: inFlight.current })) return;
            version.current = body.v;
            if (body.changed && body.notes) {
                revisions.current = rememberRevisions(revisions.current, body.notes);
                setNotes(body.notes);
            }
        } catch {
            setOnline(false);
        }
    }, [urls.feed]);

    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        let stopped = false;
        const loop = async () => {
            clearTimeout(timer);
            if (stopped || document.hidden) return;
            await poll();
            if (!stopped && !document.hidden) timer = setTimeout(loop, POLL_MS);
        };
        const visibility = () => {
            clearTimeout(timer);
            if (!document.hidden) void loop();
        };
        timer = setTimeout(loop, POLL_MS);
        document.addEventListener('visibilitychange', visibility);
        return () => {
            stopped = true;
            clearTimeout(timer);
            document.removeEventListener('visibilitychange', visibility);
        };
    }, [poll]);

    /** One write: counted while on its way (a poll meanwhile is dropped), the next poll fetches the whole list again. */
    const send = async (method: 'POST' | 'PATCH' | 'DELETE', url: string, data?: unknown): Promise<Response | null> => {
        inFlight.current++;
        try {
            return await fetch(url, { method, credentials: 'same-origin', headers: headers(), body: data === undefined ? undefined : JSON.stringify(data) });
        } catch {
            return null;
        } finally {
            inFlight.current--;
            writes.current++;
            version.current = '';
        }
    };

    const fail = async (res: Response | null) => {
        if (res && (res.status === 401 || res.status === 419)) setExpired(true);
        setError(res ? await reason(res) : 'تعذّر الاتصال. تحققي من الإنترنت وأعيدي المحاولة.');
    };

    // ─── Writes, each shown at once and taken back if the server refuses it ───
    const add = async (section: string, body: string): Promise<boolean> => {
        if (minLength && tooShort(body, minLength)) {
            setError(`اكتبي المشكلة في ${minLength} أحرف على الأقل.`);
            return false;
        }
        const key = typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`;
        setError(null);
        setLocal((l) => ({ ...l, pending: [...l.pending, { key, section, body }] }));
        const extra = honeypot ? { [honeypot]: trap.current?.value ?? '' } : {};
        const res = await send('POST', urls.store, { section, body, client_key: key, ...extra });
        if (res?.ok) {
            const { note } = (await res.json()) as { note: TeamNote };
            setNotes((list) => upsert(list, note));
            setLocal((l) => ({ ...l, pending: l.pending.filter((p) => p.key !== key) }));
            return true;
        }
        setLocal((l) => ({ ...l, pending: l.pending.filter((p) => p.key !== key) }));
        await fail(res);
        return false;
    };

    /**
     * One change of a note's text or status, after any change of the same note still on its way, from the newest revision
     * seen. Saved, or someone else's change came first (409): the server's row goes on the board either way.
     */
    const change = (note: TeamNote, data: { body?: string; status?: NoteStatus }): Promise<WriteOutcome> => {
        const update = urls.update;
        if (!update) return Promise.resolve('refused');
        const job = async (): Promise<WriteOutcome> => {
            const extra = honeypot ? { [honeypot]: trap.current?.value ?? '' } : {};
            const res = await send('PATCH', noteUrl(update, note.id), { ...data, revision: revisionFor(revisions.current, note), ...extra });
            const outcome = writeOutcome(res?.status ?? null);
            if (res && (outcome === 'saved' || outcome === 'stale')) {
                const answer = (await res.json().catch(() => null)) as { note?: TeamNote; message?: string } | null;
                const latest = answer?.note;
                if (latest) {
                    revisions.current = rememberRevisions(revisions.current, [latest]);
                    setNotes((list) => upsert(list, latest));
                }
                if (outcome === 'stale') setError(staleNotice(answer?.message, data.body));
            } else {
                if (outcome === 'gone') setNotes((list) => without(list, note.id));
                await fail(res);
            }
            return outcome;
        };
        const run = (chains.current[note.id] ?? Promise.resolve()).then(job, job);
        chains.current[note.id] = run.catch(() => undefined);
        return run;
    };

    const setStatus = async (note: TeamNote, status: NoteStatus) => {
        if (status === note.status || !editable) return;
        setError(null);
        setLocal((l) => ({ ...l, statuses: { ...l.statuses, [note.id]: status } }));
        await change(note, { status });
        setLocal((l) => ({ ...l, statuses: dropIfSame(l.statuses, note.id, status) }));
    };

    const setBody = async (note: TeamNote, body: string): Promise<WriteOutcome> => {
        if (body === note.body || !editable) return 'saved';
        if (minLength && tooShort(body, minLength)) {
            setError(`اكتبي المشكلة في ${minLength} أحرف على الأقل.`);
            return 'refused';
        }
        setError(null);
        setLocal((l) => ({ ...l, bodies: { ...l.bodies, [note.id]: body } }));
        const outcome = await change(note, { body });
        setLocal((l) => ({ ...l, bodies: dropIfSame(l.bodies, note.id, body) }));
        return outcome;
    };

    const remove = async (note: TeamNote) => {
        setConfirming(null);
        if (!urls.destroy) return;
        setError(null);
        setLocal((l) => ({ ...l, deleting: [...l.deleting, note.id] }));
        const res = await send('DELETE', urls.destroy(note.id));
        // Gone already (someone else deleted it): what was wanted.
        if (res?.ok || res?.status === 404) setNotes((list) => without(list, note.id));
        else await fail(res);
        setLocal((l) => ({ ...l, deleting: l.deleting.filter((id) => id !== note.id) }));
    };

    const label = (key: string) => statuses.find((s) => s.key === key)?.label ?? key;

    return (
        <>
            <div className="mx-auto max-w-[920px] rounded-[14px] border border-[#ececeb] bg-white px-4 py-7 text-[#37352f] sm:px-10 sm:py-12 lg:px-16">
                <header>
                    <div className="text-[40px] leading-none sm:text-[52px]" aria-hidden>
                        📝
                    </div>
                    <h1 className="mt-3 text-[28px] font-bold leading-tight tracking-tight sm:text-[36px]">ملاحظات الفريق</h1>
                    <p className="mt-2 text-[14px] leading-6 text-[#787774]">{intro}</p>
                    <p className="mt-3 flex items-center gap-1.5 text-[12px] text-[#9b9a97]" aria-live="polite">
                        <span className={cn('size-1.5 rounded-full', expired ? 'bg-[#e03e3e]' : online ? 'bg-[#448361]' : 'bg-[#cb912f]')} aria-hidden />
                        {expired ? 'انتهت الجلسة — أعيدي تحميل الصفحة' : online ? 'مباشر' : 'غير متصل، نحاول من جديد…'}
                    </p>
                </header>

                {/* A phone: the four sections one tap away, with what is open in each. */}
                <nav aria-label="الأقسام" className="mt-6 flex flex-wrap gap-1.5 sm:hidden">
                    {sections.map((s) => (
                        <a key={s.key} href={`#notes-${s.key}`} className="rounded-full border border-[#e9e9e7] px-3 py-1.5 text-[13px] text-[#37352f] active:bg-[#f1f1ef]">
                            {s.label} <span className="text-[#9b9a97]">{openCount(notes, local, s.key)}</span>
                        </a>
                    ))}
                </nav>

                {error && (
                    <div role="alert" className="mt-6 flex items-start justify-between gap-3 rounded-[6px] bg-[#fbe4e4] px-3 py-2 text-[14px] text-[#5d1715]">
                        <span>{error}</span>
                        <button type="button" onClick={() => setError(null)} className="shrink-0 text-[13px] underline">
                            إخفاء
                        </button>
                    </div>
                )}

                {honeypot && (
                    // Out of sight and out of the tab order: a person never fills it.
                    <div aria-hidden="true" className="sr-only">
                        <label>
                            اتركي هذا الحقل فارغًا
                            <input ref={trap} type="text" name={honeypot} tabIndex={-1} autoComplete="off" defaultValue="" />
                        </label>
                    </div>
                )}

                {sections.map((section) => (
                    <Section
                        key={section.key}
                        section={section}
                        rows={sectionRows(notes, local, section.key)}
                        open={openCount(notes, local, section.key)}
                        statuses={statuses}
                        editable={editable}
                        canManage={canManage}
                        canDelete={canManage && urls.destroy !== undefined}
                        maxLength={maxLength}
                        label={label}
                        onAdd={(body) => add(section.key, body)}
                        onStatus={setStatus}
                        onBody={setBody}
                        onDelete={setConfirming}
                    />
                ))}

                {footer}
            </div>

            <Modal
                open={confirming !== null}
                onClose={() => setConfirming(null)}
                title="حذف المشكلة؟"
                description="تُحذف نهائيًا من الجدول، ويبقى أثرها في سجل التدقيق."
                footer={
                    <>
                        <Button variant="ghost" onClick={() => setConfirming(null)}>
                            إلغاء
                        </Button>
                        <Button variant="danger" icon={<Trash2 />} onClick={() => confirming && remove(confirming)}>
                            حذف
                        </Button>
                    </>
                }
            >
                <p className="whitespace-pre-wrap break-words rounded-[6px] bg-[#f7f7f5] px-3 py-2 text-[14px] text-[#37352f]">{confirming?.body}</p>
            </Modal>
        </>
    );
}

interface RowActions {
    editable: boolean;
    canManage: boolean;
    canDelete: boolean;
    maxLength: number;
    label: (key: string) => string;
    onStatus: (note: TeamNote, status: NoteStatus) => void;
    onBody: (note: TeamNote, body: string) => Promise<WriteOutcome>;
    onDelete: (note: TeamNote) => void;
}

function Section({ section, rows, open, statuses, onAdd, ...actions }: RowActions & {
    section: Option;
    rows: ReturnType<typeof sectionRows>;
    open: number;
    statuses: Option[];
    onAdd: (body: string) => Promise<boolean>;
}) {
    return (
        <section id={`notes-${section.key}`} className="mt-10 scroll-mt-20 first-of-type:mt-8" aria-labelledby={`notes-${section.key}-title`}>
            <h2 id={`notes-${section.key}-title`} className="flex items-baseline gap-1.5 px-0.5 text-[18px] font-semibold sm:text-[20px]">
                {section.label}
                <span className="text-[14px] font-normal text-[#9b9a97]">· {open === 0 ? 'لا شيء مفتوح' : `${open} مفتوحة`}</span>
            </h2>

            <div role="table" aria-label={section.label} className="mt-2 border-b border-t border-[#e9e9e7] text-[14px]">
                <div role="row" className="hidden h-9 grid-cols-[minmax(0,1fr)_10rem] text-[13px] text-[#9b9a97] sm:grid">
                    <div role="columnheader" className="flex items-center gap-1.5 px-2">
                        <Type className="size-3.5" aria-hidden /> المشكلة
                    </div>
                    <div role="columnheader" className="flex items-center gap-1.5 border-s border-[#e9e9e7] px-2">
                        <CircleDot className="size-3.5" aria-hidden /> الحالة
                    </div>
                </div>

                {rows.map((row) =>
                    row.kind === 'pending' ? (
                        <div key={row.key} role="row" className="grid border-t border-[#e9e9e7] text-[#9b9a97] sm:grid-cols-[minmax(0,1fr)_10rem]">
                            <div role="cell" className="whitespace-pre-wrap break-words px-2 pb-1 pt-2 leading-6 sm:pb-2">{row.body}</div>
                            <div role="cell" className="flex items-center gap-1.5 px-2 pb-2 text-[12px] sm:border-s sm:border-[#e9e9e7] sm:py-2">
                                <Loader2 className="size-3.5 animate-spin" aria-hidden /> يُحفظ…
                            </div>
                        </div>
                    ) : (
                        <NoteRow key={row.note.id} note={row.note} statuses={statuses} {...actions} />
                    ),
                )}

                <AddRow section={section} maxLength={actions.maxLength} onAdd={onAdd} />
            </div>
        </section>
    );
}

function NoteRow({ note, statuses, editable, canManage, canDelete, maxLength, label, onStatus, onBody, onDelete }: RowActions & { note: TeamNote; statuses: Option[] }) {
    const [editing, setEditing] = useState<string | null>(null);
    // Enter or Escape has closed the editor: the blur that may follow it saves nothing.
    const closed = useRef(false);
    const solved = !isOpen(note.status);
    const pill = <StatusPill status={note.status} label={label(note.status)} />;
    // The managers' small line: who added it, who set its status, who changed it last.
    const names = canManage
        ? [noteOrigin(note), note.status_by && note.status !== 'new' ? `${label(note.status)}: ${note.status_by}` : null, lastChange(note)].filter(Boolean).join(' · ')
        : '';

    const open = () => {
        closed.current = false;
        setEditing(note.body);
    };
    const cancel = () => {
        closed.current = true;
        setEditing(null);
    };
    const save = async () => {
        if (editing === null || closed.current) return;
        closed.current = true;
        const text = editing.trim();
        setEditing(null);
        if (text === '' || text === note.body) return;
        // Refused (too short, offline, a limit): the words come back into the line. Someone else's change came first: the
        // latest is shown and her words are in the notice above the board.
        if ((await onBody(note, text)) === 'refused') {
            closed.current = false;
            setEditing((now) => now ?? text);
        }
    };

    return (
        <div role="row" className={cn('group/row grid border-t border-[#e9e9e7] transition-colors hover:bg-[#f7f7f5] sm:grid-cols-[minmax(0,1fr)_10rem]', solved && 'text-[#9b9a97]')}>
            <div role="cell" className="min-w-0 px-2 pb-1 pt-2 sm:pb-2">
                {editing !== null ? (
                    <AutoText
                        value={editing}
                        maxLength={maxLength}
                        label="نص المشكلة"
                        onChange={setEditing}
                        onEnter={save}
                        onEscape={cancel}
                        onBlur={save}
                    />
                ) : editable ? (
                    <button type="button" onClick={open} className="block w-full cursor-text whitespace-pre-wrap break-words text-start leading-6 outline-none focus-visible:rounded-[3px] focus-visible:bg-[#f1f1ef]" title="اضغطي للتعديل">
                        {note.body}
                    </button>
                ) : (
                    <p className="whitespace-pre-wrap break-words leading-6">{note.body}</p>
                )}
                {names && editing === null && (
                    <p className="mt-0.5 text-[12px] leading-5 text-[#b4b4b0] sm:opacity-0 sm:transition-opacity sm:group-hover/row:opacity-100 sm:group-focus-within/row:opacity-100">{names}</p>
                )}
            </div>
            <div role="cell" className="flex items-start px-2 pb-2 sm:border-s sm:border-[#e9e9e7] sm:pt-2">
                {editable ? (
                    <Dropdown
                        label={`حالة المشكلة: ${label(note.status)}`}
                        align="start"
                        trigger={({ open }) => (
                            <span className={cn('inline-flex items-center gap-0.5 rounded-[4px] p-0.5', open ? 'bg-[#e9e9e7]' : 'hover:bg-[#ebebea]')}>
                                {pill}
                                <ChevronDown className="size-3.5 text-[#9b9a97]" aria-hidden />
                            </span>
                        )}
                    >
                        <div dir="rtl">
                            {statuses.map((s) => (
                                <DropdownItem key={s.key} onClick={() => onStatus(note, s.key as NoteStatus)} className={cn(s.key === note.status && 'bg-[#f2f2f0]')}>
                                    <StatusPill status={s.key as NoteStatus} label={s.label} />
                                </DropdownItem>
                            ))}
                            {canDelete && (
                                <>
                                    <DropdownSeparator />
                                    <DropdownItem destructive onClick={() => onDelete(note)}>
                                        <Trash2 /> حذف المشكلة
                                    </DropdownItem>
                                </>
                            )}
                        </div>
                    </Dropdown>
                ) : (
                    pill
                )}
            </div>
        </div>
    );
}

function StatusPill({ status, label }: { status: NoteStatus; label: string }) {
    const tone = STATUS_TONE[status] ?? STATUS_TONE.new;
    return (
        <span className={cn('inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2 py-0.5 text-[13px] leading-5', tone.pill)}>
            <span className={cn('size-2 rounded-full', tone.dot)} aria-hidden />
            {label}
        </span>
    );
}

/** The «+ إضافة» row: a click turns it into a line to type in; Enter adds (and stays open for the next), Escape closes. */
function AddRow({ section, maxLength, onAdd }: { section: Option; maxLength: number; onAdd: (body: string) => Promise<boolean> }) {
    const [text, setText] = useState<string | null>(null);

    const submit = () => {
        const body = (text ?? '').trim();
        if (body === '') return;
        setText('');
        // Refused: the words come back into the line (unless something else was typed meanwhile).
        void onAdd(body).then((ok) => !ok && setText((now) => (now ? now : body)));
    };

    if (text === null) {
        return (
            <button type="button" onClick={() => setText('')} className="flex h-9 w-full items-center gap-1.5 border-t border-[#e9e9e7] px-2 text-[14px] text-[#9b9a97] transition-colors hover:bg-[#f7f7f5] hover:text-[#37352f]">
                <Plus className="size-4" aria-hidden /> إضافة
            </button>
        );
    }

    return (
        <div className="border-t border-[#e9e9e7] bg-[#fbfbfa] px-2 py-1.5">
            <AutoText
                value={text}
                maxLength={maxLength}
                label={`مشكلة جديدة في ${section.label}`}
                placeholder="اكتبي المشكلة ثم Enter…"
                onChange={setText}
                onEnter={submit}
                onEscape={() => setText(null)}
                onBlur={() => (text ?? '').trim() === '' && setText(null)}
            />
            {text.length > maxLength - 100 && <p className="mt-1 text-[12px] text-[#9b9a97]">{text.length} / {maxLength}</p>}
        </div>
    );
}

/** A line that grows with its text: Enter saves, Shift+Enter starts a new line, Escape lets go. */
function AutoText({ value, maxLength, label, placeholder, onChange, onEnter, onEscape, onBlur }: {
    value: string;
    maxLength: number;
    label: string;
    placeholder?: string;
    onChange: (value: string) => void;
    onEnter: () => void;
    onEscape: () => void;
    onBlur: () => void;
}) {
    const ref = useRef<HTMLTextAreaElement>(null);

    useEffect(() => {
        const el = ref.current;
        if (!el) return;
        el.style.height = 'auto';
        el.style.height = `${el.scrollHeight}px`;
    }, [value]);

    useEffect(() => {
        const el = ref.current;
        el?.focus();
        el?.setSelectionRange(el.value.length, el.value.length);
    }, []);

    const keys = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        if (e.nativeEvent.isComposing) return;
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            onEnter();
        } else if (e.key === 'Escape') {
            e.preventDefault();
            onEscape();
        }
    };

    return (
        <textarea
            ref={ref}
            rows={1}
            value={value}
            maxLength={maxLength}
            aria-label={label}
            placeholder={placeholder}
            enterKeyHint="done"
            onChange={(e) => onChange(e.target.value)}
            onKeyDown={keys}
            onBlur={onBlur}
            className="block w-full resize-none overflow-hidden border-0 bg-transparent p-0 text-[14px] leading-6 text-[#37352f] outline-none placeholder:text-[#b4b4b0] focus:ring-0"
        />
    );
}
