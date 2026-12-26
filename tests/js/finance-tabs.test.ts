import { describe, expect, it } from 'vitest';
import { NAV } from '@/lib/nav';

describe('the finance tabs (owner, 2026-12-26)', () => {
    const tabs = NAV.flatMap((g) => g.sections).find((s) => s.label === 'المالية')!.tabs.map((t) => t.label);

    it('puts the revenue page right after the summary', () => {
        expect(tabs.slice(0, 2)).toEqual(['الملخص المالي', 'الإيرادات']);
    });

    it('has no cash drawer tabs', () => {
        expect(tabs.filter((t) => t.includes('الصندوق'))).toEqual([]);
    });
});
