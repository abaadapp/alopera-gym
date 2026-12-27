import { useForm } from '@inertiajs/react';
import PaymentPicker, { type SaleMethod } from '@/Components/Gym/PaymentPicker';
import { clientKey } from '@/Components/Inventory/parts';
import { ChoiceCard, Field, Select } from '@/Components/ui';
import { useCurrency } from '@/hooks/useShared';
import { money, packageSessions } from '@/lib/format';
import { roleForService, teamFor, type TeamOption } from '@/lib/team';

/** A nutrition or training package in the sale windows (GymPresenter::salePackages); none for who may not sell them. */
export interface SalePackage {
    id: number;
    name: string;
    service: 'training' | 'nutrition';
    sessions_count: number;
    validity_label: string;
    price: string;
    /** What is collected: the price and its VAT. */
    due: string;
    trainer_id: number | null;
}

const GROUPS = [
    { service: 'nutrition', title: 'باقات التغذية' },
    { service: 'training', title: 'باقات التدريب الشخصي' },
] as const;

/**
 * The sale of a nutrition or training package from the membership sale window: chosen in the same list as the plans,
 * sold by its own route (PtController::store) — paid in full at the desk, on its own invoice, with no coupon, manual
 * discount or payment link, which are the memberships'.
 */
export function usePackageSale(memberId: number, packages: SalePackage[]) {
    const form = useForm({ pt_package_id: '', trainer_id: '', payment_method: '' as SaleMethod | '', payment_reference: '', client_key: clientKey() });
    const chosen = packages.find((p) => String(p.id) === form.data.pt_package_id) ?? null;

    return {
        form,
        packages,
        chosen,
        ready: chosen !== null && form.data.payment_method !== '',
        choose: (p: SalePackage) => {
            form.clearErrors();
            // The person picked for the other kind of package is not carried over.
            form.setData((d) => ({ ...d, pt_package_id: String(p.id), trainer_id: chosen?.service === p.service ? d.trainer_id : '' }));
        },
        clear: () => {
            form.clearErrors();
            form.setData((d) => ({ ...d, pt_package_id: '', trainer_id: '' }));
        },
        submit: (onSold: () => void) => form.post(route('club.pt.store', memberId), {
            // A new key for the next sale: the one sent is spent (SubmittedOnce).
            onSuccess: () => { form.reset(); form.setData('client_key', clientKey()); onSold(); },
        }),
    };
}

export type PackageSale = ReturnType<typeof usePackageSale>;

/** The nutrition packages, then the training ones, as cards under the plans. */
export function PackageChoices({ sale, onChoose }: { sale: PackageSale; onChoose: () => void }) {
    const currency = useCurrency();

    return (
        <>
            {GROUPS.map(({ service, title }) => {
                const items = sale.packages.filter((p) => p.service === service);
                if (items.length === 0) return null;

                return (
                    <div key={service} role="group" aria-label={title}>
                        <p className="mb-2 text-sm font-medium">{title}</p>
                        <div className="grid gap-2 sm:grid-cols-2">
                            {items.map((p) => (
                                <ChoiceCard key={p.id} selected={sale.chosen?.id === p.id} onClick={() => { sale.choose(p); onChoose(); }}>
                                    <span className="block text-sm font-medium">{p.name}</span>
                                    <span className="block text-xs text-muted">{p.sessions_count > 0 ? packageSessions(p.sessions_count) : 'بلا جلسات متابعة'} · {p.validity_label}</span>
                                    <span className="mt-1 block text-sm font-semibold num">{money(p.price, currency)}</span>
                                </ChoiceCard>
                            ))}
                        </div>
                    </div>
                );
            })}
        </>
    );
}

/** Who follows her and how she pays, once a package is chosen. */
export function PackageSaleFields({ sale, trainers }: { sale: PackageSale; trainers: TeamOption[] }) {
    const { form, chosen } = sale;
    if (!chosen) return null;
    const nutrition = chosen.service === 'nutrition';
    const errors = form.errors as Record<string, string | undefined>;
    // Left empty: the package's own coach when it has one, else the coach with the fewest packages (FairAssignment).
    const unchosen = chosen.trainer_id ? (nutrition ? 'أخصائية الباقة' : 'مدرب الباقة') : 'توزيع تلقائي (للأقل مشتركات)';

    return (
        <>
            {errors.pt_package_id && <p className="text-xs text-red-600">{errors.pt_package_id}</p>}
            <Field label={nutrition ? 'الأخصائية' : 'المدرب'} error={errors.trainer_id}>
                <Select value={form.data.trainer_id} onChange={(e) => form.setData('trainer_id', e.target.value)} placeholder={unchosen}>
                    {teamFor(trainers, roleForService(chosen.service), form.data.trainer_id).map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                </Select>
            </Field>
            <PaymentPicker
                method={form.data.payment_method}
                reference={form.data.payment_reference}
                onMethod={(m) => form.setData('payment_method', m)}
                onReference={(v) => form.setData('payment_reference', v)}
                // PaidSales names its field «method».
                errors={{ payment_method: errors.payment_method ?? errors.method, payment_reference: errors.payment_reference }}
            />
        </>
    );
}

/** The package's price to the total collected, as QuoteBox shows a membership's. */
export function PackageTotal({ sale }: { sale: PackageSale }) {
    const currency = useCurrency();
    if (!sale.chosen) return null;
    const { price, due } = sale.chosen;
    const tax = Number(due) - Number(price);

    return (
        <dl className="space-y-1.5 rounded-2xl bg-brand-50/70 p-4 text-sm">
            <div className="flex justify-between"><dt className="text-muted">سعر الباقة</dt><dd className="num">{money(price, currency)}</dd></div>
            {tax > 0 && <div className="flex justify-between"><dt className="text-muted">ضريبة القيمة المضافة</dt><dd className="num">{money(tax, currency)}</dd></div>}
            <div className="flex justify-between border-t border-brand-200 pt-2 text-base font-semibold"><dt>الإجمالي</dt><dd className="num">{money(due, currency)}</dd></div>
        </dl>
    );
}
