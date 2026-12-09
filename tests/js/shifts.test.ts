import { describe, expect, it } from 'vitest';
import { minutes, requestTone, stateLabel, stateTone } from '@/lib/shifts';

describe('staff shift labels (2026-12-09)', () => {
    it('says the minutes as Arabic agrees them', () => {
        expect(minutes(1)).toBe('دقيقة واحدة');
        expect(minutes(2)).toBe('دقيقتان');
        expect(minutes(5)).toBe('5 دقائق');
        expect(minutes(12)).toBe('12 دقيقة');
    });

    it('reads each state', () => {
        expect(stateLabel({ state: 'absent' })).toBe('غائبة');
        expect(stateLabel({ state: 'on_shift', late: 12 })).toBe('متأخرة 12 دقيقة');
        expect(stateLabel({ state: 'done', late: 0, early: 0 })).toBe('حضرت في الوقت');
        expect(stateLabel({ state: 'done', late: 12, early: 5 })).toBe('متأخرة 12 دقيقة · خرجت مبكرًا 5 دقائق');
        expect(stateLabel({ state: 'leave' })).toBe('إجازة');
    });

    it('colours late and absent apart from on time', () => {
        expect(stateTone({ state: 'done' })).toBe('green');
        expect(stateTone({ state: 'done', late: 3 })).toBe('amber');
        expect(stateTone({ state: 'absent' })).toBe('red');
        expect(requestTone('pending')).toBe('amber');
    });
});
