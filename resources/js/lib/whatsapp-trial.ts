/** A trial send's state as WhatsAppMessagesController::trialStatus reports it. */
export interface TrialStatus { status: string; error: string | null; logged: boolean }

export interface TrialView { label: string; tone: 'green' | 'amber' | 'red' | 'gray'; done: boolean }

/**
 * «إرسال تجربة»: what the owner reads about her trial, and whether to stop asking (WhatsApp answered for good). Queued
 * and sending are not yet an answer; sent, delivered and read are WhatsApp's own steps; failed carries Meta's reason.
 * The development driver answers without sending: said plainly, never «وصلت».
 */
export function trialView(s: TrialStatus | null): TrialView {
    if (!s) return { label: 'جارٍ الإرسال…', tone: 'gray', done: false };
    if (s.logged) return { label: 'سُجّلت فقط: الخادم في وضع التجربة (WHATSAPP_DRIVER=log)، فلم يُرسل شيء فعلًا.', tone: 'amber', done: true };
    switch (s.status) {
        case 'queued':
        case 'scheduled':
        case 'sending':
            return { label: 'في الطابور، تُرسل الآن…', tone: 'gray', done: false };
        case 'sent':
            return { label: 'قبلتها Meta وأرسلتها، بانتظار التسليم…', tone: 'amber', done: false };
        case 'delivered':
            return { label: 'وصلت إلى الرقم.', tone: 'green', done: true };
        case 'read':
            return { label: 'وصلت وقُرئت.', tone: 'green', done: true };
        case 'uncertain':
            return { label: s.error ?? 'نتيجة الإرسال غير مؤكدة.', tone: 'amber', done: true };
        default:
            return { label: `لم تُرسل: ${s.error ?? 'رفضها واتساب.'}`, tone: 'red', done: true };
    }
}
