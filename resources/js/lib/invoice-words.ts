/** Choices and words on an invoice's page that depend on how it was paid and what it sells (QA FIN-06, FIN-12). */

type PaidWith = { id: number; kind: string; status: string; method: string; gateway: boolean; from_credit?: boolean };

/**
 * The refund method a credit note's refund starts on: the way the invoice was last paid, when money can go back that way
 * (Paymob only for a payment made through it), else cash. Whoever refunds can still choose another.
 */
export function defaultRefundMethod(payments: PaidWith[], choices: string[]): string {
    const paid = payments.filter((p) => p.kind === 'payment' && p.status === 'completed' && !p.from_credit);
    const last = paid.reduce<PaidWith | undefined>((a, p) => (!a || p.id > a.id ? p : a), undefined);
    const method = last ? (last.gateway ? 'paymob' : last.method) : 'cash';

    return choices.includes(method) ? method : 'cash';
}

/** What a paid invoice brings to life, by its lines' kinds (InvoiceController::categoriesOf): null when nothing. */
export function activatedBy(categories: string[] | undefined): string | null {
    const kinds = categories ?? [];
    if (kinds.includes('membership') && kinds.includes('pt')) return 'الاشتراك وباقة التدريب';
    if (kinds.includes('membership')) return 'الاشتراك';
    if (kinds.includes('pt')) return 'باقة التدريب';

    return null;
}

/** What else voiding the invoice undoes (ActivatePaidItems::handleVoided, ReturnInvoicedStock), by what it sells. */
export function voidNote(categories: string[] | undefined): string | null {
    const kinds = categories ?? [];
    const parts = [
        kinds.includes('membership') && 'الاشتراك المرتبط بانتظار الدفع يُلغى أيضًا.',
        kinds.includes('pt') && 'باقة التدريب الشخصي بانتظار الدفع تُلغى أيضًا.',
        kinds.includes('gift') && 'الهدية غير المدفوعة تُلغى أيضًا.',
        kinds.includes('products') && 'المنتجات التي خرجت من المخزون بهذه الفاتورة تعود إليه.',
    ].filter(Boolean);

    return parts.length ? parts.join(' ') : null;
}
