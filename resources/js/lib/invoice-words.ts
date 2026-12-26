import { money } from '@/lib/format';

/** Choices and words on an invoice's page that depend on how it was paid and what it sells (QA FIN-06, FIN-12). */

type PaidWith = { id: number; kind: string; status: string; method: string; gateway: boolean; from_credit?: boolean };

/**
 * The refund method a credit note's refund starts on: the way the invoice was last paid, when money can go back that way
 * (Paymob only for a payment made through it), else cash, or the first choice where the club takes none. Whoever refunds can still choose another.
 */
export function defaultRefundMethod(payments: PaidWith[], choices: string[]): string {
    const paid = payments.filter((p) => p.kind === 'payment' && p.status === 'completed' && !p.from_credit);
    const last = paid.reduce<PaidWith | undefined>((a, p) => (!a || p.id > a.id ? p : a), undefined);
    const method = last ? (last.gateway ? 'paymob' : last.method) : 'cash';

    return choices.includes(method) ? method : choices.includes('cash') ? 'cash' : (choices[0] ?? 'cash');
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

/** Bank transfers recorded on an invoice and still waiting for approval (Payment::pendingTransfers). */
export type PendingTransfer = { amount: string; count: number };

/**
 * The payment dialogs' warning before money is taken at the desk on an invoice whose bank transfer still waits for
 * approval — the owner's decision (2026-12-09): a warning, not a block. Null when nothing waits, or when the payment
 * being recorded is itself a transfer (it waits for approval the same way).
 */
export function pendingTransferWarning(pending: PendingTransfer | null | undefined, method: string, currency: string): string | null {
    if (!pending || pending.count < 1 || method === 'bank_transfer') return null;
    const what = pending.count === 1 ? 'تحويل بنكي' : pending.count === 2 ? 'تحويلان بنكيان' : `${pending.count} تحويلات بنكية`;

    return `على هذه الفاتورة ${what} بانتظار الاعتماد بمبلغ ${money(pending.amount, currency)}، تأكدي قبل قبض المبلغ.`;
}
