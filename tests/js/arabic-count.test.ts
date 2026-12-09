import { describe, expect, it } from 'vitest';
import { arabicCount, bookingCount, dayPrefix, memberCount, timesCount } from '@/lib/format';

describe('Arabic counts (QA RCP-16, WEB-10)', () => {
    it('words one and two, and agrees the noun with the number', () => {
        expect(timesCount(1)).toBe('مرة واحدة');
        expect(timesCount(2)).toBe('مرتان');
        expect(timesCount(3)).toBe('3 مرات');
        expect(timesCount(10)).toBe('10 مرات');
        expect(timesCount(11)).toBe('11 مرة');
        expect(timesCount(0)).toBe('0 مرة');
    });

    it('counts members as women', () => {
        expect(memberCount(1)).toBe('مشتركة واحدة');
        expect(memberCount(2)).toBe('مشتركتان');
        expect(memberCount(3)).toBe('3 مشتركات');
        expect(memberCount(25)).toBe('25 مشتركة');
        expect(memberCount(1250)).toBe('1,250 مشتركة');
    });

    it('puts the accusative on 11–99 and the plain singular on round hundreds', () => {
        expect(bookingCount(1)).toBe('حجز واحد');
        expect(bookingCount(2)).toBe('حجزان');
        expect(bookingCount(7)).toBe('7 حجوزات');
        expect(bookingCount(12)).toBe('12 حجزًا');
        expect(bookingCount(100)).toBe('100 حجز');
        expect(bookingCount(102)).toBe('102 حجز');
        expect(bookingCount(103)).toBe('103 حجوزات');
        expect(bookingCount(111)).toBe('111 حجزًا');
        expect(bookingCount(null)).toBe('0 حجز');
    });

    it('takes any noun', () => {
        expect(arabicCount(4, { one: 'حصة واحدة', two: 'حصتان', few: 'حصص', many: 'حصة' })).toBe('4 حصص');
    });
});

describe('a clock time on another day (QA WEB-09)', () => {
    const now = new Date(2026, 11, 9, 14, 0);

    it('says nothing for today, «غدًا» for tomorrow and the date further on', () => {
        expect(dayPrefix(new Date(2026, 11, 9, 23, 59).toISOString(), now)).toBe('');
        expect(dayPrefix(new Date(2026, 11, 10, 13, 49).toISOString(), now)).toBe('غدًا ');
        expect(dayPrefix(new Date(2026, 11, 8, 9, 0).toISOString(), now)).toBe('أمس ');
        expect(dayPrefix(new Date(2026, 11, 12, 9, 0).toISOString(), now)).toBe('12 ديسمبر 2026 ');
        expect(dayPrefix(null, now)).toBe('');
    });

    it('crosses a month end', () => {
        expect(dayPrefix(new Date(2027, 0, 1, 1, 0).toISOString(), new Date(2026, 11, 31, 20, 0))).toBe('غدًا ');
    });
});
