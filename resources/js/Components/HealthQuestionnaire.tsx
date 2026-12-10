import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';
import type { HealthAnswers, HealthQuestion } from '@/lib/health';

type T = (text: string, vars?: Record<string, string | number>) => string;

/**
 * The health questionnaire, the same in every form that asks it (owner's decision, 2026-12-10): reception's «مشتركة
 * جديدة» and «اشتراك جديد» (the staff answers for her), the website's sign-up and the payment link's page (she answers,
 * and confirms they are true). Each question is «نعم» or «لا»; a «نعم» asks for a short detail. The questions come
 * from the server (HealthQuestions::forFrontend); on the website `t` gives their English or Urdu.
 *
 * `tone` only dresses it for where it stands: the panel's look, or the website's.
 */
export default function HealthQuestionnaire({
    questions, answers, onChange, errors = {}, notes, onNotes, ack, onAck, t = (s) => s, tone = 'panel', readOnly = false, intro,
}: {
    questions: HealthQuestion[];
    answers: HealthAnswers;
    onChange: (answers: HealthAnswers) => void;
    errors?: Record<string, string | undefined>;
    /** «ملاحظات صحية أخرى» (her health notes), when the form takes them. */
    notes?: string;
    onNotes?: (v: string) => void;
    /** «أقرّ بصحة هذه المعلومات», on her own forms. */
    ack?: boolean;
    onAck?: (v: boolean) => void;
    t?: T;
    tone?: 'panel' | 'site';
    /** Shown, not changed (who may not edit members). */
    readOnly?: boolean;
    intro?: ReactNode;
}) {
    const site = tone === 'site';
    const set = (key: string, patch: Partial<HealthAnswers[string]>) => onChange({ ...answers, [key]: { ...answers[key], ...patch } });
    const field = site
        ? 'h-12 w-full min-w-0 rounded-2xl border border-[rgba(22,19,15,0.18)] bg-white px-4 text-base outline-none focus:border-[var(--site-gold)] focus:ring-2 focus:ring-[var(--site-gold)]/25 aria-[invalid=true]:border-[#A33A22]'
        : 'input';
    const errorText = site ? 'text-sm text-[#A33A22]' : 'text-[12px] text-red-600';
    const muted = site ? 'text-[#5E5648]' : 'text-[#6b7280]';

    return (
        <div className="flex flex-col gap-3">
            {intro && <div className={cn('text-[13px] leading-6', muted)}>{intro}</div>}
            {errors.health && <p className={cn('m-0', errorText)}>{errors.health}</p>}
            <ol className="m-0 flex list-none flex-col gap-2.5 p-0">
                {questions.map((q, i) => {
                    const a = answers[q.key] ?? { answer: '', detail: '' };
                    const answerError = errors[`health.${q.key}.answer`];
                    const detailError = errors[`health.${q.key}.detail`];
                    return (
                        <li key={q.key} className={cn('flex flex-col gap-2.5 rounded-2xl border p-3 sm:p-3.5',
                            a.answer === 'yes' ? (site ? 'border-[var(--site-gold)] bg-[#FBF6EA]' : 'border-amber-300 bg-amber-50/60') : site ? 'border-[rgba(26,22,18,0.1)] bg-white' : 'border-line bg-white',
                            answerError && (site ? 'border-[#A33A22]' : 'border-red-300'))}>
                            <div className="flex flex-col gap-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                                <p id={`hq-${q.key}`} className={cn('m-0 min-w-0 text-[15px] leading-6', site ? 'font-semibold' : 'font-medium text-ink')}>
                                    <span className={cn('num me-1.5', muted)}>{i + 1}.</span>{t(q.text)}
                                </p>
                                <div role="radiogroup" aria-labelledby={`hq-${q.key}`} className="grid shrink-0 grid-cols-2 gap-2 sm:w-44">
                                    {(['yes', 'no'] as const).map((v) => {
                                        const on = a.answer === v;
                                        return (
                                            <button
                                                key={v}
                                                type="button"
                                                role="radio"
                                                aria-checked={on}
                                                disabled={readOnly}
                                                onClick={() => set(q.key, { answer: v })}
                                                className={cn('h-11 rounded-full border text-[15px] font-semibold transition-colors disabled:cursor-default',
                                                    on && v === 'yes' && (site ? 'border-[var(--site-ink)] bg-[var(--site-ink)] text-[var(--site-gold)]' : 'border-amber-600 bg-amber-600 text-white'),
                                                    on && v === 'no' && (site ? 'border-[var(--site-ink)] bg-[var(--site-ink)] text-white' : 'border-[#111] bg-[#111] text-white'),
                                                    !on && (site ? 'border-[rgba(26,22,18,0.2)] bg-white hover:border-[var(--site-ink)]' : 'border-line bg-white text-[#374151] hover:border-[#9ca3af]'))}
                                            >
                                                {v === 'yes' ? t('نعم') : t('لا')}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                            {answerError && <p className={cn('m-0', errorText)}>{answerError}</p>}
                            {a.answer === 'yes' && (
                                <label className="flex flex-col gap-1">
                                    <span className={cn('text-[13px]', muted)}>{t('التفاصيل باختصار')}</span>
                                    <input
                                        className={field}
                                        value={a.detail}
                                        maxLength={300}
                                        readOnly={readOnly}
                                        onChange={(e) => set(q.key, { detail: e.target.value })}
                                        aria-invalid={!!detailError}
                                        placeholder={t('مثال: ضغط، تحت العلاج')}
                                    />
                                    {detailError && <span className={errorText}>{detailError}</span>}
                                </label>
                            )}
                        </li>
                    );
                })}
            </ol>

            {onNotes && (
                <label className="flex flex-col gap-1.5">
                    <span className={cn('text-sm', site ? 'font-semibold' : 'font-medium text-ink')}>{t('ملاحظات صحية أخرى')} <span className={cn('font-normal', muted)}>({t('اختياري')})</span></span>
                    <textarea
                        rows={2}
                        className={cn(field, 'h-auto py-2.5', site ? '' : 'min-h-[72px]')}
                        value={notes ?? ''}
                        maxLength={2000}
                        readOnly={readOnly}
                        onChange={(e) => onNotes(e.target.value)}
                        placeholder={t('حساسية، إصابة قديمة، أي شيء تودّين أن تعرفه المدرّبة…')}
                    />
                    {errors.health_notes && <span className={errorText}>{errors.health_notes}</span>}
                </label>
            )}

            {onAck && (
                <label className="flex cursor-pointer items-start gap-3 text-[15px] leading-6">
                    <input type="checkbox" checked={!!ack} onChange={(e) => onAck(e.target.checked)} className={cn('mt-0.5 size-5 shrink-0', site ? 'accent-[#C9A042]' : 'accent-[#111]')} />
                    <span className="flex flex-col">
                        <span className="font-semibold">{t('أقرّ بصحة هذه المعلومات')}</span>
                        {errors.health_ack && <span className={errorText}>{errors.health_ack}</span>}
                    </span>
                </label>
            )}
        </div>
    );
}

