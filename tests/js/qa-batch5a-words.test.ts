import { describe, expect, it } from 'vitest';
import { auditEvent, auditSubject } from '@/lib/audit';
import { basketCount } from '@/lib/format';
import { activatedBy, defaultRefundMethod, voidNote } from '@/lib/invoice-words';
import { payoutProgress } from '@/lib/payroll';

describe('a payroll run’s progress (ADM-04)', () => {
    it('does not count a bank transfer waiting for its receipt as paid', () => {
        const items = [
            { paid_at: '2026-12-01', payout: { number: 'PO-1' } },
            { paid_at: null, payout: { number: 'PO-2', status: 'awaiting_receipt' } },
        ];
        expect(payoutProgress(items)).toEqual({ paid: 1, waiting: 1, total: 2, text: '1 من 2 صُرفت · 1 بتحويل بنكي بانتظار الإيصال أو الاعتماد' });
    });

    it('says nothing of transfers when none waits', () => {
        expect(payoutProgress([{ paid_at: '2026-12-01', payout: null }, { paid_at: null, payout: null }]).text).toBe('1 من 2 صُرفت');
    });
});

describe('the audit log in words (ADM-08)', () => {
    it('names the events the server writes', () => {
        expect(auditEvent('invoice.voided')).toBe('إلغاء فاتورة');
        expect(auditEvent('payroll.payout_requested')).toBe('طلب صرف بتحويل بنكي');
        expect(auditEvent('membership.frozen')).toBe('تجميد اشتراك');
        expect(auditEvent('branch.deleted')).toBe('حذف فرع');
    });

    it('reads an unlisted model event from its parts, and leaves anything else to its key', () => {
        expect(auditEvent('supplier.created')).toBe('إضافة مورد');
        expect(auditEvent('membership.updated')).toBe('تعديل اشتراك');
        expect(auditEvent('class_schedule.deleted')).toBe('حذف موعد حصة أسبوعي');
        expect(auditEvent('something.new')).toBeNull();
    });

    it('names record types, aliases and class names alike, and keeps an unknown one as written', () => {
        expect(auditSubject('invoice')).toBe('فاتورة');
        expect(auditSubject('PayrollRun')).toBe('مسيرة رواتب');
        expect(auditSubject('StaffAttendance')).toBe('حضور موظف');
        expect(auditSubject('Widget')).toBe('Widget');
    });
});

describe('the refund a credit note starts on (FIN-06)', () => {
    const pay = (id: number, method: string, extra: Partial<{ kind: string; status: string; gateway: boolean; from_credit: boolean }> = {}) => ({ id, method, kind: 'payment', status: 'completed', gateway: false, from_credit: false, ...extra });
    const desk = ['cash', 'bank_transfer', 'card', 'other'];

    it('is the way the invoice was last paid', () => {
        expect(defaultRefundMethod([pay(2, 'card'), pay(1, 'cash')], desk)).toBe('card');
        expect(defaultRefundMethod([pay(1, 'cash'), pay(2, 'bank_transfer')], desk)).toBe('bank_transfer');
    });

    it('is Paymob for an online payment only where Paymob is offered, else cash', () => {
        expect(defaultRefundMethod([pay(1, 'paymob', { gateway: true })], [...desk, 'paymob'])).toBe('paymob');
        expect(defaultRefundMethod([pay(1, 'paymob', { gateway: true })], desk)).toBe('cash');
    });

    it('ignores refunds, cancelled payments and credit moved in, and is cash with nothing paid', () => {
        expect(defaultRefundMethod([pay(3, 'card', { kind: 'refund' }), pay(2, 'card', { status: 'cancelled' }), pay(1, 'other', { from_credit: true })], desk)).toBe('cash');
        expect(defaultRefundMethod([], desk)).toBe('cash');
    });
});

describe('an invoice’s words by what it sells (FIN-12)', () => {
    it('promises a membership or a package only when the invoice sells one', () => {
        expect(activatedBy(['membership'])).toBe('الاشتراك');
        expect(activatedBy(['pt'])).toBe('باقة التدريب');
        expect(activatedBy(['membership', 'pt'])).toBe('الاشتراك وباقة التدريب');
        expect(activatedBy(['products'])).toBeNull();
        expect(activatedBy(undefined)).toBeNull();
    });

    it('says what voiding undoes', () => {
        expect(voidNote(['membership'])).toBe('الاشتراك المرتبط بانتظار الدفع يُلغى أيضًا.');
        expect(voidNote(['products'])).toBe('المنتجات التي خرجت من المخزون بهذه الفاتورة تعود إليه.');
        expect(voidNote(['other'])).toBeNull();
    });
});

describe('a basket’s size at the till (FIN-10)', () => {
    it('counts lines, and pieces only when they are more', () => {
        expect(basketCount(0, 0)).toBe('لا أصناف');
        expect(basketCount(1, 1)).toBe('صنف واحد');
        expect(basketCount(2, 2)).toBe('صنفان');
        expect(basketCount(2, 3)).toBe('صنفان · 3 قطع');
        expect(basketCount(1, 2)).toBe('صنف واحد · قطعتان');
        expect(basketCount(3, 11)).toBe('3 أصناف · 11 قطعة');
        expect(basketCount(11, 11)).toBe('11 صنفًا');
        expect(basketCount(100, 100)).toBe('100 صنف');
    });
});
