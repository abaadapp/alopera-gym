import { useEffect, useState } from 'react';
import { useCurrency } from '@/hooks/useShared';
import { money } from '@/lib/format';
import { xsrf } from '@/lib/http';

/** The price of a membership as the sale will record it (MembershipController::quote): before payment, at the desk. */
export interface Quote {
    price: string;
    signup_fee: string;
    credit: string;
    discount: string;
    total: string;
    vat_rate?: number;
    tax?: string;
    due?: string;
    coupon_error: string | null;
    discount_error?: string | null;
    ends_on: string;
}

export interface QuoteParams {
    member_id: number;
    membership_plan_id: string;
    coupon_code: string;
    /** A manual discount: counted only for who may give one, as the sale does. */
    discount?: string;
    upgrade_from?: number | null;
}

/** Asks the server for the price while the form changes (a short pause first, the previous question dropped). */
export function useQuote(params: QuoteParams, enabled: boolean) {
    const [quote, setQuote] = useState<Quote | null>(null);
    const [loading, setLoading] = useState(false);
    const { member_id, membership_plan_id, coupon_code, discount = '', upgrade_from } = params;

    useEffect(() => {
        if (!enabled || !membership_plan_id) {
            setQuote(null);
            return;
        }
        const controller = new AbortController();
        const id = setTimeout(async () => {
            setLoading(true);
            try {
                const query: Record<string, string | number> = { member_id, membership_plan_id };
                if (coupon_code.trim()) query.coupon_code = coupon_code.trim();
                if (Number(discount) > 0) query.discount = discount;
                if (upgrade_from) query.upgrade_from = upgrade_from;
                const res = await fetch(route('club.memberships.quote', query), {
                    headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                if (res.ok) setQuote(await res.json());
            } catch {
                /* aborted */
            } finally {
                setLoading(false);
            }
        }, 300);
        return () => {
            clearTimeout(id);
            controller.abort();
        };
    }, [enabled, member_id, membership_plan_id, coupon_code, discount, upgrade_from]);

    return { quote, loading };
}

/** The price line by line to the total due: plan, signup fee, credit, discounts, VAT. */
export function QuoteBox({ quote, loading }: { quote: Quote | null; loading: boolean }) {
    const currency = useCurrency();
    if (!quote) return loading ? <p className="text-sm text-muted">جارٍ حساب السعر…</p> : null;
    return (
        <div className="rounded-2xl bg-brand-50/70 p-4 text-sm">
            <dl className="space-y-1.5">
                <div className="flex justify-between"><dt className="text-muted">سعر الباقة</dt><dd className="num">{money(quote.price, currency)}</dd></div>
                {Number(quote.signup_fee) > 0 && <div className="flex justify-between"><dt className="text-muted">رسوم التسجيل</dt><dd className="num">{money(quote.signup_fee, currency)}</dd></div>}
                {Number(quote.credit) > 0 && <div className="flex justify-between text-emerald-700"><dt>رصيد العضوية الحالية</dt><dd className="num">− {money(quote.credit, currency)}</dd></div>}
                {Number(quote.discount) > 0 && <div className="flex justify-between text-emerald-700"><dt>الخصم</dt><dd className="num">− {money(quote.discount, currency)}</dd></div>}
                {Number(quote.tax ?? 0) > 0 ? (
                    <>
                        <div className="flex justify-between border-t border-brand-200 pt-2"><dt className="text-muted">الإجمالي قبل الضريبة</dt><dd className="num">{money(quote.total, currency)}</dd></div>
                        <div className="flex justify-between"><dt className="text-muted">ضريبة القيمة المضافة (<span className="num">{quote.vat_rate}%</span>)</dt><dd className="num">{money(quote.tax ?? 0, currency)}</dd></div>
                        <div className="flex justify-between text-base font-semibold"><dt>الإجمالي</dt><dd className="num">{money(quote.due ?? quote.total, currency)}</dd></div>
                    </>
                ) : (
                    <div className="flex justify-between border-t border-brand-200 pt-2 text-base font-semibold"><dt>الإجمالي</dt><dd className="num">{money(quote.total, currency)}</dd></div>
                )}
            </dl>
            {quote.coupon_error && <p className="mt-2 text-xs font-medium text-red-600">{quote.coupon_error}</p>}
            {quote.discount_error && <p className="mt-2 text-xs font-medium text-red-600">{quote.discount_error}</p>}
        </div>
    );
}
