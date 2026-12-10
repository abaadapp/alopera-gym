/**
 * The health questionnaire's answers in the browser (App\Modules\Gym\Support\HealthQuestions is where the questions
 * are defined; every form gets them as a prop and draws them with Components/HealthQuestionnaire). The server checks
 * everything again; this only guides.
 */
export interface HealthQuestion {
    key: string;
    /** The question as she is asked it (Arabic; the website translates it with t()). */
    text: string;
    /** Its short label, for her file. */
    label: string;
}

export type HealthAnswer = { answer: 'yes' | 'no' | ''; detail: string };
export type HealthAnswers = Record<string, HealthAnswer>;

/** Every question unanswered, or as she answered them before (a member's saved answers). */
export function healthAnswers(questions: HealthQuestion[], saved?: Record<string, { answer?: string | null; detail?: string | null } | undefined> | null): HealthAnswers {
    return Object.fromEntries(questions.map((q) => {
        const s = saved?.[q.key];
        const answer = s?.answer === 'yes' || s?.answer === 'no' ? s.answer : '';
        return [q.key, { answer, detail: answer === 'yes' ? (s?.detail ?? '') : '' }];
    }));
}

/** Has any question been answered (an edit that touches none sends none)? */
export function anyAnswered(answers: HealthAnswers): boolean {
    return Object.values(answers).some((a) => a.answer !== '');
}

/** Is any answer «نعم» (the file's warning)? */
export function anyYes(answers: Record<string, { answer?: string | null } | undefined> | null | undefined): boolean {
    return Object.values(answers ?? {}).some((a) => a?.answer === 'yes');
}

/**
 * What is still missing, as the form's errors under each question: an answer, or the detail of a «نعم». Keyed as the
 * server keys them (health.<key>.answer, health.<key>.detail), so the same places show both.
 */
export function healthErrors(questions: HealthQuestion[], answers: HealthAnswers, t: (s: string) => string = (s) => s): Record<string, string> {
    const e: Record<string, string> = {};
    for (const q of questions) {
        const a = answers[q.key];
        if (!a || (a.answer !== 'yes' && a.answer !== 'no')) e[`health.${q.key}.answer`] = t('أجيبي بنعم أو لا.');
        else if (a.answer === 'yes' && !a.detail.trim()) e[`health.${q.key}.detail`] = t('اكتبي التفاصيل باختصار.');
    }
    return e;
}

/** The answers as the server takes them: a detail only with «نعم». */
export function healthPayload(answers: HealthAnswers): Record<string, { answer: string; detail: string | null }> {
    return Object.fromEntries(Object.entries(answers).map(([k, a]) => [k, { answer: a.answer, detail: a.answer === 'yes' ? a.detail.trim() || null : null }]));
}

/** Is this error key one of the questionnaire's (health, health.<key>.answer, health_ack, health_notes)? */
export function isHealthError(key: string): boolean {
    return key === 'health' || key.startsWith('health.') || key === 'health_ack' || key === 'health_notes';
}
