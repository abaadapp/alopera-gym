import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';

const post = vi.fn();
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { tenant: { currency: 'OMR' }, auth: { permissions: [] } } }),
    useForm: (initial: Record<string, string>) => {
        const [data, set] = useState(initial);
        return {
            data, errors: {}, processing: false, clearErrors: () => {}, reset: () => set(initial),
            setData: (a: string | ((d: Record<string, string>) => Record<string, string>), v?: string) => set((d) => (typeof a === 'function' ? a(d) : { ...d, [a]: v as string })),
            post: (url: string) => post(url, data),
        };
    },
    Link: ({ children }: { children: React.ReactNode }) => <a>{children}</a>,
    router: { on: () => () => {} },
}));

import { PackageChoices, PackageSaleFields, PackageTotal, usePackageSale, type SalePackage } from '@/Components/Gym/PackageSale';

const base = { sessions_count: 0, validity_label: 'شهر', trainer_id: null };
const packages: SalePackage[] = [
    { ...base, id: 1, name: 'تدريب 8', service: 'training', sessions_count: 8, price: '80.000', due: '84.000' },
    { ...base, id: 2, name: 'التغذية العامة', service: 'nutrition', price: '2.000', due: '2.100' },
];
const trainers = [{ id: 5, name: 'ضحى', role: 'nutritionist' }, { id: 6, name: 'شهد', role: 'trainer' }];

function Window({ list = packages, onChoose = () => {} }: { list?: SalePackage[]; onChoose?: () => void }) {
    const sale = usePackageSale(9, list);
    return (
        <>
            <PackageChoices sale={sale} onChoose={onChoose} />
            <PackageSaleFields sale={sale} trainers={trainers} />
            <PackageTotal sale={sale} />
            <button onClick={sale.clear}>plan</button>
            <button disabled={!sale.ready} onClick={() => sale.submit(() => {})}>sell</button>
        </>
    );
}

beforeAll(() => {
    (globalThis as unknown as { route: (n: string, id: number) => string }).route = (n, id) => `/${n}/${id}`;
});
beforeEach(() => post.mockClear());
afterEach(cleanup);

describe('the packages in the membership sale window', () => {
    it('counts the sessions in Arabic', () => {
        render(<Window list={[{ ...packages[0], sessions_count: 12 }]} />);
        expect(screen.getByText(/12 جلسة/)).toBeTruthy();
    });

    it('lists nutrition then training, and nothing for who sells no packages', () => {
        const { unmount } = render(<Window />);
        expect(screen.getAllByRole('group').map((g) => g.getAttribute('aria-label'))).toEqual(['باقات التغذية', 'باقات التدريب الشخصي']);
        unmount();
        render(<Window list={[]} />);
        expect(screen.queryByRole('group')).toBeNull();
    });

    it('sells the chosen nutrition package with a nutritionist, once a payment method is picked', () => {
        const onChoose = vi.fn();
        render(<Window onChoose={onChoose} />);
        fireEvent.click(screen.getByText('التغذية العامة'));
        expect(onChoose).toHaveBeenCalledOnce();
        expect(screen.getByText('الأخصائية')).toBeTruthy();
        expect(screen.queryByText('المدرب')).toBeNull();
        expect(screen.getByText('ضريبة القيمة المضافة')).toBeTruthy();
        expect(screen.queryByText('رابط دفع للمشتركة')).toBeNull();

        const sell = screen.getByText('sell') as HTMLButtonElement;
        expect(sell.disabled).toBe(true);
        fireEvent.click(screen.getByText('بطاقة (الشبكة)'));
        fireEvent.click(sell);
        expect(post).toHaveBeenCalledWith('/club.pt.store/9', expect.objectContaining({ pt_package_id: '2', trainer_id: '', payment_method: 'card' }));
    });

    it('lets go of the package when a plan is chosen', () => {
        render(<Window />);
        fireEvent.click(screen.getByText('تدريب 8'));
        expect(screen.getByText('المدرب')).toBeTruthy();
        fireEvent.click(screen.getByText('plan'));
        expect(screen.queryByText('المدرب')).toBeNull();
        expect((screen.getByText('sell') as HTMLButtonElement).disabled).toBe(true);
    });
});
