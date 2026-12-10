import { describe, expect, it } from 'vitest';
import { defaultMethod, defaultMode, looseErrors, normalizePhone, phoneReady, samePhone, stepForErrors, submitLabel } from '@/lib/subscription-wizard';

describe('«اشتراك جديد»: which step a refused field sends back to', () => {
    it('opens the first step holding an error', () => {
        expect(stepForErrors({})).toBeNull();
        expect(stepForErrors({ phone: 'رقم الهاتف مسجّل لعضو آخر.' })).toBe(0);
        expect(stepForErrors({ coupon_code: 'x', payment_reference: 'y' })).toBe(2);
        expect(stepForErrors({ starts_on: 'x', phone: 'y' })).toBe(0);
        // PaidSales names its fields method/reference: the payment step.
        expect(stepForErrors({ method: 'اختاري طريقة الدفع.' })).toBe(3);
        expect(stepForErrors({ reference: 'x' })).toBe(3);
    });

    it('keeps an error of no field on the payment step and says it at the top', () => {
        expect(stepForErrors({ error: 'الدرج مغلق.' })).toBe(3);
        expect(looseErrors({ error: 'الدرج مغلق.', phone: 'x', amount: undefined })).toEqual(['الدرج مغلق.']);
    });
});

describe('the phone, as the server stores it (Phone::normalize)', () => {
    it('makes a local Omani number international and reads Arabic digits', () => {
        expect(normalizePhone('9123 4567')).toBe('96891234567');
        expect(normalizePhone('+968 9123-4567')).toBe('96891234567');
        expect(normalizePhone('0096891234567')).toBe('96891234567');
        expect(normalizePhone('٩١٢٣٤٥٦٧')).toBe('96891234567');
        expect(normalizePhone('۹۱۲۳۴۵۶۷')).toBe('96891234567');
        expect(normalizePhone('+966 50 123 4567')).toBe('966501234567');
    });

    it('is looked up only once it is long enough', () => {
        expect(phoneReady('9123')).toBe(false);
        expect(phoneReady('9123 4567')).toBe(true);
    });

    it('finds the registered subscriber with exactly that number, not one that only contains it', () => {
        const hits = [{ id: 1, phone: '968912345670' }, { id: 2, phone: '96891234567' }];
        expect(samePhone('91234567', hits)?.id).toBe(2);
        expect(samePhone('91234568', hits)).toBeNull();
        expect(samePhone('912', hits)).toBeNull();
    });
});

describe('new or renewal, as the member page decides it', () => {
    it('renews for one who has had a membership, starts a new one otherwise', () => {
        expect(defaultMode(null)).toBe('new');
        expect(defaultMode({ membership: null, has_memberships: false })).toBe('new');
        expect(defaultMode({ membership: null, has_memberships: true })).toBe('renewal');
        expect(defaultMode({ membership: { status: 'active' } })).toBe('renewal');
    });
});

describe('«اشتراك جديد»: no cash, the WhatsApp link first, health on the first step', () => {
    it('starts on the payment link while online payment works, else on nothing', () => {
        expect(defaultMethod(true)).toBe('link');
        expect(defaultMethod(false)).toBe('');
    });

    it('says what the last button does for each method', () => {
        expect(submitLabel('link')).toBe('إرسال رابط الدفع');
        expect(submitLabel('card')).toBe('تأكيد الدفع والاشتراك');
        expect(submitLabel('')).toBe('تأكيد الدفع والاشتراك');
    });

    it('sends a refused health answer back to the subscriber step, under its question', () => {
        expect(stepForErrors({ 'health.chronic.answer': 'أجيبي بنعم أو لا.', coupon_code: 'x' })).toBe(0);
        expect(stepForErrors({ health: 'أجيبي عن الأسئلة الصحية.' })).toBe(0);
        expect(looseErrors({ 'health.doctor.detail': 'x', health_notes: 'y' })).toEqual([]);
    });
});
