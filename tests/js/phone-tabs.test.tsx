import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { cleanup, render } from '@testing-library/react';

const { shared } = vi.hoisted(() => ({ shared: { current: { role: '', permissions: [] as string[], sales: true, employee: null as number | null } } }));
vi.mock('@/hooks/useShared', () => ({
    useShared: () => ({ auth: { user: { role_key: shared.current.role, employee_id: shared.current.employee } }, modules: { sales: shared.current.sales, inventory: true } }),
    useCan: () => (permission: string) => shared.current.permissions.includes(permission),
}));
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ url: '/app' }) }));

import { usePhoneTabs } from '@/lib/nav';

beforeAll(() => {
    (globalThis as unknown as { route: (name?: string) => unknown }).route = (name?: string) => (name ? `/${name}` : { current: (p: string) => p === 'club.reception' });
});
afterEach(cleanup);

function Tabs() {
    const { tabs } = usePhoneTabs();
    return <ul>{tabs.map((t) => <li key={t.route} data-active={t.active || undefined}>{t.label}</li>)}</ul>;
}

const labels = (role: string, permissions: string[], sales = true, employee: number | null = null) => {
    shared.current = { role, permissions, sales, employee };
    const { container } = render(<Tabs />);
    return [...container.querySelectorAll('li')].map((li) => li.textContent);
};

const RECEPTION = ['checkin.perform', 'checkin.view', 'members.view', 'members.manage', 'memberships.view', 'pos.sell', 'classes.view', 'pt.view', 'invoices.view'];

describe('the phone bottom bar', () => {
    it('gives reception her day: reception, members, the till and the entries', () => {
        expect(labels('reception', RECEPTION)).toEqual(['الاستقبال', 'المشتركين', 'نقطة البيع', 'سجل الدخول']);
    });

    it('puts «دوامي» fourth for an account with an employee file (2026-12-09)', () => {
        expect(labels('reception', RECEPTION, true, 7)).toEqual(['الاستقبال', 'المشتركين', 'نقطة البيع', 'دوامي']);
        expect(labels('nutritionist', ['nutrition.view'], true, 9)).toEqual(['مشتركاتي', 'دوامي']);
    });

    it('gives a trainer her sessions, her trainees\' files and the club schedule, nothing she cannot open', () => {
        const trainer = ['members.view', 'memberships.view', 'plans.view', 'classes.view', 'pt.view', 'attendance.mark', 'training.files'];
        expect(labels('trainer', trainer)).toEqual(['حصصي', 'متدرباتي', 'تدريب شخصي', 'جدول النادي']);
        expect(labels('trainer', trainer, true, 4)).toEqual(['حصصي', 'متدرباتي', 'تدريب شخصي', 'دوامي']);
        // A trainer role the owner took the training files off: the schedule takes their place.
        expect(labels('trainer', trainer.filter((p) => p !== 'training.files'))).toEqual(['حصصي', 'تدريب شخصي', 'جدول النادي', 'المشتركين']);
    });

    it('gives a nutritionist her subscribers first, then the members she registers (2026-12-15)', () => {
        expect(labels('nutritionist', ['nutrition.view'])).toEqual(['مشتركاتي']);
        const nutritionist = ['nutrition.view', 'notes.view', 'members.view', 'members.manage', 'members.documents'];
        expect(labels('nutritionist', nutritionist)).toEqual(['مشتركاتي', 'المشتركين']);
        expect(labels('nutritionist', nutritionist, true, 9)).toEqual(['مشتركاتي', 'دوامي', 'المشتركين']);
    });

    it('never shows the till when the sales module is off', () => {
        expect(labels('reception', RECEPTION, false)).not.toContain('نقطة البيع');
    });

    it('fills a custom role from the screens it holds, four at most', () => {
        expect(labels('custom', ['dashboard.view', 'checkin.perform', 'members.view', 'pos.sell', 'classes.view'])).toEqual(['الرئيسية', 'الاستقبال', 'المشتركين', 'نقطة البيع']);
    });

    it('lights the open screen', () => {
        shared.current = { role: 'reception', permissions: RECEPTION, sales: true };
        const { container } = render(<Tabs />);
        expect(container.querySelector('[data-active]')?.textContent).toBe('الاستقبال');
    });
});
