import { afterEach, describe, expect, it, vi } from 'vitest';
import { week } from '@/lib/format';

describe('week', () => {
    afterEach(() => vi.useRealTimers());

    it('starts at the server day and runs seven days across a month end', () => {
        expect(week('2026-12-29')).toEqual(['2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02', '2027-01-03', '2027-01-04']);
    });

    it('ignores the phone clock: a phone still on yesterday gets the club day', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-05T21:30:00Z')); // 01:30 on the 6th in Muscat, the 5th in UTC
        expect(week('2026-12-06')[0]).toBe('2026-12-06');
    });
});
