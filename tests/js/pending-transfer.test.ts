import { describe, expect, it } from 'vitest';
import { pendingTransferWarning } from '@/lib/invoice-words';

// Owner's decision (2026-12-09): before cash or a card is taken on an invoice with a bank transfer still waiting for
// approval, the payment dialog warns — it never blocks.
describe('the warning before taking money while a bank transfer waits', () => {
    const one = { amount: '20.000', count: 1 };

    it('warns for cash and card, with the amount waiting', () => {
        expect(pendingTransferWarning(one, 'cash', 'OMR')).toBe('على هذه الفاتورة تحويل بنكي بانتظار الاعتماد بمبلغ 20.000 ر.ع، تأكدي قبل قبض المبلغ.');
        expect(pendingTransferWarning(one, 'card', 'OMR')).toContain('تحويل بنكي بانتظار الاعتماد');
        expect(pendingTransferWarning(one, 'other', 'OMR')).not.toBeNull();
    });

    it('says how many when more than one waits, with their sum', () => {
        expect(pendingTransferWarning({ amount: '35.500', count: 2 }, 'cash', 'OMR')).toBe('على هذه الفاتورة تحويلان بنكيان بانتظار الاعتماد بمبلغ 35.500 ر.ع، تأكدي قبل قبض المبلغ.');
        expect(pendingTransferWarning({ amount: '60.000', count: 3 }, 'cash', 'OMR')).toBe('على هذه الفاتورة 3 تحويلات بنكية بانتظار الاعتماد بمبلغ 60.000 ر.ع، تأكدي قبل قبض المبلغ.');
    });

    it('says nothing when no transfer waits, or when the payment itself is a transfer', () => {
        expect(pendingTransferWarning(null, 'cash', 'OMR')).toBeNull();
        expect(pendingTransferWarning(undefined, 'cash', 'OMR')).toBeNull();
        expect(pendingTransferWarning(one, 'bank_transfer', 'OMR')).toBeNull();
    });
});
