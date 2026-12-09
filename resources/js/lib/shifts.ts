import { time } from '@/lib/format';

/** Staff shifts (2026-12-09): how a planned day reads from the punches, in the club's words. */
export type ShiftState = 'upcoming' | 'not_in_yet' | 'on_shift' | 'done' | 'no_checkout' | 'absent' | 'leave' | 'cancelled';

export type ShiftDef = { id: number; name: string; kind: 'work' | 'break'; color: string | null; starts_at: string; ends_at: string; archived: boolean };

export type Person = {
    day_id: number;
    employee_id: number;
    employee: string | null;
    status: 'work' | 'leave' | 'cancelled';
    source: 'pattern' | 'manual' | 'swap' | 'request';
    note: string | null;
    starts_at: string;
    ends_at: string;
    changed: boolean;
    state?: ShiftState;
    late?: number;
    early?: number;
    in?: string | null;
    out?: string | null;
};

export type Gap = { from: string; to: string };

export type Tone = 'green' | 'amber' | 'red' | 'gray' | 'blue' | 'violet';

/** The club week starts on Saturday. */
export const WEEK_ORDER = [6, 0, 1, 2, 3, 4, 5];

/** Minutes with Arabic number agreement: «دقيقة واحدة»، «دقيقتان»، «5 دقائق»، «12 دقيقة». */
export function minutes(n: number): string {
    if (n === 1) return 'دقيقة واحدة';
    if (n === 2) return 'دقيقتان';
    if (n >= 3 && n <= 10) return `${n} دقائق`;
    return `${n} دقيقة`;
}

/** What a person's day says, in a short line: «متأخرة 12 دقيقة · خرجت مبكرًا 5 دقائق». */
export function stateLabel(p: { state?: ShiftState; late?: number; early?: number }): string {
    const late = p.late ? `متأخرة ${minutes(p.late)}` : '';
    const early = p.early ? `خرجت مبكرًا ${minutes(p.early)}` : '';
    switch (p.state) {
        case 'upcoming': return 'لم يبدأ دوامها';
        case 'not_in_yet': return 'لم تحضر بعد';
        case 'on_shift': return late || 'حاضرة';
        case 'done': return [late, early].filter(Boolean).join(' · ') || 'حضرت في الوقت';
        case 'no_checkout': return [late, 'لم تسجل انصرافًا'].filter(Boolean).join(' · ');
        case 'absent': return 'غائبة';
        case 'leave': return 'إجازة';
        case 'cancelled': return 'ملغى';
        default: return '';
    }
}

export function stateTone(p: { state?: ShiftState; late?: number; early?: number }): Tone {
    switch (p.state) {
        case 'absent': return 'red';
        case 'no_checkout': return 'amber';
        case 'on_shift': case 'done': return p.late || p.early ? 'amber' : 'green';
        case 'leave': return 'violet';
        case 'not_in_yet': return 'blue';
        default: return 'gray';
    }
}

/** «1:00 م – 4:00 م», read in the page's own direction (no LTR isolate: the times carry Arabic ص/م). */
export function span(from: string, to: string): string {
    return `${time(from)} – ${time(to)}`;
}

/** A request's status as a badge tone. */
export function requestTone(status: string): Tone {
    return ({ pending: 'amber', awaiting_colleague: 'blue', approved: 'green', rejected: 'red', declined: 'gray', withdrawn: 'gray' } as Record<string, Tone>)[status] ?? 'gray';
}
