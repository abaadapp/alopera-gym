import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { cleanup, render } from '@testing-library/react';
import type { CatalogueGroup, PackageFeed, PlanFeed, RenderedSection, SiteChrome } from '@/types/site';

const chrome: SiteChrome = {
    theme: { accent: '#8A6700', ink: '#16130F', surface: '#F6F3EE' },
    announcement: null,
    header: { links: [], cta: null, show_login: true },
    footer: { line: null, links: [], show_hours: true, show_social: true },
    home_url: '/',
    preview: false,
};

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { chrome, tenant: { name: 'Alopera Gym', currency: 'OMR' }, member: null, flash: {}, errors: {} } }),
    useForm: (data: Record<string, string>) => ({ data, setData: () => {}, post: () => {}, reset: () => {}, processing: false, errors: {} }),
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => <a href={href} {...rest}>{children}</a>,
    Head: () => null,
    router: { on: () => () => {} },
}));
vi.mock('@/lib/cart', () => ({ useCart: () => ({ count: 0 }) }));
vi.mock('@/Components/ui', () => ({ Flash: () => null }));

import Home from '@/Pages/Site/Home';

beforeAll(() => {
    (globalThis as unknown as { route: (name: string) => string }).route = (name: string) => `/${name}`;
});

afterEach(cleanup);

const site = {
    is_published: true, announcement: null, contact_phone: null, whatsapp_number: null, contact_email: null, address: null,
    map_url: null, working_hours: [], social_links: {}, logo_url: '/brand/alopera-gym-logo.png', signup_enabled: true, shop_open: false,
};

const plan = (id: number, name: string, extra: Partial<PlanFeed> = {}): PlanFeed => ({
    id, name, description: null, price: '29', signup_fee: null, duration_label: 'شهر', type_label: 'دخول النادي', features: [], is_featured: false,
    allows_gym: true, allows_classes: false, join_url: `/join?plan=${id}`, ...extra,
});

const pkg = (id: number, name: string, extra: Partial<PackageFeed> = {}): PackageFeed => ({
    id, service: 'training', name, description: null, features: [], price: '80.000', sessions_count: 8, session_minutes: 60,
    validity_days: 60, validity_months: null, duration_label: '60 يومًا', whatsapp_group: false, gift_url: null, ...extra,
});

function show(groups: CatalogueGroup[], allUrl?: string) {
    const section: RenderedSection = { id: 'pricing', type: 'plans', tone: 'white', data: { title: 'الأسعار', featured_label: '', button_label: '', button: null }, feed: { groups, plans: [], currency: 'OMR', contact_url: '/contact', all_url: allUrl } };
    return render(<Home site={site} seo={{ title: 'Alopera Gym' }} page={{ sections: [section] }} />);
}

describe('the price list on the website', () => {
    it('shows each group under its heading, in order, with prices to three decimals', () => {
        const { container } = show([
            { key: 'regular', kind: 'plans', title: 'اشتراكات اللياقة والأجهزة', items: [plan(1, 'شهري')] },
            { key: 'offer', kind: 'plans', title: 'عروض الافتتاح', items: [plan(2, 'عرض الافتتاح', { offer_ends_on: '2026-12-31', gift_url: '/gift/2' })] },
            { key: 'training', kind: 'packages', title: 'التدريب الشخصي', items: [pkg(3, '8 جلسات')] },
            { key: 'nutrition', kind: 'packages', title: 'باقات المتابعة الغذائية', items: [pkg(4, 'متابعة 3 أشهر', { service: 'nutrition', sessions_count: 6, duration_label: '3 أشهر', features: ['خطة غذائية'], whatsapp_group: true })] },
        ]);
        const headings = [...container.querySelectorAll('#pricing h3')].map((h) => h.textContent);
        expect(headings.filter((h) => ['اشتراكات اللياقة والأجهزة', 'عروض الافتتاح', 'التدريب الشخصي', 'باقات المتابعة الغذائية'].includes(h ?? ''))).toEqual(
            ['اشتراكات اللياقة والأجهزة', 'عروض الافتتاح', 'التدريب الشخصي', 'باقات المتابعة الغذائية'],
        );
        const text = container.textContent ?? '';
        expect(text).toContain('29.000');
        expect(text).toContain('العرض حتى 31 ديسمبر 2026');
        expect(text).toContain('جلسات المتابعة: 6 جلسات');
        expect(text).toContain('مدة المتابعة: 3 أشهر');
        expect(text).toContain('خطة غذائية');
        expect(text).toContain('تُضاف المشتركة إلى مجموعة واتساب تفاعلية مع أخصائيات التغذية طوال فترة الاشتراك');
        expect(container.querySelector('a[href="/join?plan=1"]')).not.toBeNull();
        expect(container.querySelector('a[href="/gift/2"]')).not.toBeNull();
        expect(container.querySelector('a[href="#pricing-nutrition"]')).not.toBeNull();
    });

    it('says when a package has no follow-up sessions and no WhatsApp note unless the owner turned it on', () => {
        const { container } = show([{ key: 'nutrition', kind: 'packages', title: 'باقات المتابعة الغذائية', items: [pkg(5, 'استشارة', { service: 'nutrition', sessions_count: 0, duration_label: null })] }]);
        const text = container.textContent ?? '';
        expect(text).toContain('بلا جلسات متابعة');
        expect(text).not.toContain('مجموعة واتساب');
        expect(text).not.toContain('دقيقة للجلسة');
        // One group: no row of chips.
        expect(container.querySelector('nav[aria-label="مجموعات الأسعار"]')).toBeNull();
    });

    it('leads a nutrition package to the sign-up, with no membership, and leaves a training package to be asked about (2026-12-15)', () => {
        const { container } = show([
            { key: 'training', kind: 'packages', title: 'التدريب الشخصي', items: [pkg(4, 'تدريب')] },
            { key: 'nutrition', kind: 'packages', title: 'باقات المتابعة الغذائية', items: [pkg(5, 'التغذية العامة', { service: 'nutrition', price: '2.000', join_url: '/join?package=5' })] },
        ]);
        const joins = [...container.querySelectorAll('a')].filter((a) => a.getAttribute('href')?.startsWith('/join'));
        expect(joins.map((a) => a.getAttribute('href'))).toEqual(['/join?package=5']);
        expect(container.querySelectorAll('a[href="/site.contact"], a[href="/contact"]').length).toBe(2);
    });

    it('links a group the limit cut short to all of it on the plans page, even with the owner\'s button left empty', () => {
        const { container } = show([
            { key: 'regular', kind: 'plans', title: 'اشتراكات اللياقة والأجهزة', total: 5, items: [plan(1, 'ساعة'), plan(2, 'يوم'), plan(3, 'أسبوع')] },
            { key: 'offer', kind: 'plans', title: 'عروض الافتتاح', total: 1, items: [plan(4, 'الفيروزية')] },
        ], '/plans');
        const more = [...container.querySelectorAll('a')].filter((a) => a.textContent?.includes('عرض كل الباقات'));
        expect(more.map((a) => [a.textContent?.trim(), a.getAttribute('href')])).toEqual([['عرض كل الباقات (5)', '/plans#prices-regular']]);
        // A feed from before the totals: no link.
        cleanup();
        const old = show([{ key: 'regular', kind: 'plans', title: 'اشتراكات', items: [plan(1, 'ساعة')] }], '/plans');
        expect(old.container.textContent).not.toContain('عرض كل الباقات');
    });
});
