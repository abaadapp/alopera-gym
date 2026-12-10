import { describe, expect, it } from 'vitest';
import { anyAnswered, anyYes, healthAnswers, healthErrors, healthPayload, isHealthError, type HealthQuestion } from '@/lib/health';
import en from '@/i18n/portal.en.json';
import ur from '@/i18n/portal.ur.json';

const QUESTIONS: HealthQuestion[] = [
    { key: 'chronic', text: 'هل لديكِ مرض مزمن (قلب، ضغط، سكري، ربو…)؟', label: 'أمراض مزمنة' },
    { key: 'doctor', text: 'هل نصحكِ طبيب بتجنّب الرياضة؟', label: 'نصيحة طبيب بتجنّب الرياضة' },
];

describe('the health questionnaire, in every form', () => {
    it('starts unanswered, or with her saved answers (a detail only with «نعم»)', () => {
        expect(healthAnswers(QUESTIONS)).toEqual({ chronic: { answer: '', detail: '' }, doctor: { answer: '', detail: '' } });
        expect(healthAnswers(QUESTIONS, { chronic: { answer: 'yes', detail: 'ضغط' }, doctor: { answer: 'no', detail: 'ignored' } }))
            .toEqual({ chronic: { answer: 'yes', detail: 'ضغط' }, doctor: { answer: 'no', detail: '' } });
        expect(healthAnswers(QUESTIONS, null).chronic.answer).toBe('');
    });

    it('asks for every answer, and the detail of each «نعم», under the question', () => {
        const a = healthAnswers(QUESTIONS);
        expect(Object.keys(healthErrors(QUESTIONS, a))).toEqual(['health.chronic.answer', 'health.doctor.answer']);
        a.chronic = { answer: 'yes', detail: '  ' };
        a.doctor = { answer: 'no', detail: '' };
        expect(healthErrors(QUESTIONS, a)).toEqual({ 'health.chronic.detail': 'اكتبي التفاصيل باختصار.' });
        a.chronic.detail = 'ربو';
        expect(healthErrors(QUESTIONS, a)).toEqual({});
    });

    it('sends only what the server keeps, and knows when anything was answered or is «نعم»', () => {
        const a = { chronic: { answer: 'yes' as const, detail: ' ربو ' }, doctor: { answer: 'no' as const, detail: 'x' } };
        expect(healthPayload(a)).toEqual({ chronic: { answer: 'yes', detail: 'ربو' }, doctor: { answer: 'no', detail: null } });
        expect(anyAnswered(healthAnswers(QUESTIONS))).toBe(false);
        expect(anyAnswered(a)).toBe(true);
        expect(anyYes(a)).toBe(true);
        expect(anyYes({ doctor: { answer: 'no' } })).toBe(false);
        expect(anyYes(null)).toBe(false);
    });

    it('recognises its own error keys', () => {
        expect(['health', 'health.chronic.answer', 'health_ack', 'health_notes'].every(isHealthError)).toBe(true);
        expect(isHealthError('healthy')).toBe(false);
        expect(isHealthError('phone')).toBe(false);
    });

    it('has the website words of the questionnaire in English and Urdu', () => {
        const words = ['نعم', 'لا', 'التفاصيل باختصار', 'مثال: ضغط، تحت العلاج', 'ملاحظات صحية أخرى', 'اختياري', 'أقرّ بصحة هذه المعلومات',
            'حساسية، إصابة قديمة، أي شيء تودّين أن تعرفه المدرّبة…', 'أجيبي بنعم أو لا.', 'اكتبي التفاصيل باختصار.', ...QUESTIONS.map((q) => q.text)];
        for (const w of words) {
            expect(en, w).toHaveProperty([w]);
            expect(ur, w).toHaveProperty([w]);
        }
    });
});
