import { describe, expect, it } from 'vitest';
import { trialView } from '@/lib/whatsapp-trial';

describe('trialView', () => {
    it('keeps asking until WhatsApp answers for good', () => {
        expect(trialView(null).done).toBe(false);
        expect(trialView({ status: 'queued', error: null, logged: false }).done).toBe(false);
        expect(trialView({ status: 'sent', error: null, logged: false })).toMatchObject({ tone: 'amber', done: false });
        expect(trialView({ status: 'delivered', error: null, logged: false })).toMatchObject({ tone: 'green', done: true });
        expect(trialView({ status: 'read', error: null, logged: false }).done).toBe(true);
    });

    it("shows Meta's reason for a failure", () => {
        const view = trialView({ status: 'failed', error: 'الرقم غير مسجّل في واتساب', logged: false });
        expect(view).toMatchObject({ tone: 'red', done: true });
        expect(view.label).toContain('الرقم غير مسجّل في واتساب');
    });

    it('never says delivered for what the development driver only logged', () => {
        const view = trialView({ status: 'sent', error: null, logged: true });
        expect(view.done).toBe(true);
        expect(view.label).toContain('لم يُرسل شيء');
    });
});
