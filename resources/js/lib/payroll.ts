/**
 * A run's salaries by where their money is (QA ADM-04): paid (paid_at), on a bank transfer still waiting for its receipt
 * or approval (a payout, not paid yet), or not paid out at all. A transfer waiting is not counted as paid.
 */
export function payoutProgress(items: { paid_at: string | null; payout: unknown }[]): { paid: number; waiting: number; total: number; text: string } {
    const paid = items.filter((i) => i.paid_at).length;
    const waiting = items.filter((i) => !i.paid_at && i.payout).length;
    const total = items.length;
    const text = `${paid} من ${total} صُرفت` + (waiting ? ` · ${waiting} بتحويل بنكي بانتظار الإيصال أو الاعتماد` : '');

    return { paid, waiting, total, text };
}
