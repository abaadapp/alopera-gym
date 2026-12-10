<?php

namespace App\Modules\Gym\Support;

use App\Modules\Gym\Models\Member;

/**
 * The health questionnaire (owner's decision, 2026-12-10): one list of short yes/no questions, the same in every form
 * that asks it — reception's «مشتركة جديدة» and «اشتراك جديد», the website's sign-up, the payment link's page — and
 * shown on the member's file. Each «نعم» takes a short detail; «ملاحظات صحية أخرى» stays the member's health_notes.
 *
 * Defined here only: the forms get the list as a prop (forFrontend) and draw it with one React component
 * (Components/HealthQuestionnaire); the website's English and Urdu are in resources/js/i18n/portal.*.json, under the
 * Arabic text below (HealthQuestionsTest keeps them complete).
 *
 * Kept on the member, encrypted (Member::$casts, health_answers), never written to the audit log, never put in a
 * WhatsApp message, and shown to whoever sees her health notes: her file (members.view) and her edit form
 * (members.manage).
 */
final class HealthQuestions
{
    /** key => [the question as she is asked it, the short label of her file]. */
    public const QUESTIONS = [
        'chronic' => ['هل لديكِ مرض مزمن (قلب، ضغط، سكري، ربو…)؟', 'أمراض مزمنة'],
        'injury' => ['هل تعرّضتِ لإصابة أو أجريتِ عملية جراحية خلال آخر سنة؟', 'إصابة أو عملية خلال آخر سنة'],
        'pregnancy' => ['هل أنتِ حامل، أو ولدتِ خلال آخر 6 أشهر؟', 'حمل أو ولادة خلال آخر 6 أشهر'],
        'medication' => ['هل تتناولين أدوية بانتظام؟', 'أدوية بانتظام'],
        'doctor' => ['هل نصحكِ طبيب بتجنّب الرياضة؟', 'نصيحة طبيب بتجنّب الرياضة'],
    ];

    /** Where she last answered. */
    public const SOURCES = ['reception' => 'الاستقبال', 'website' => 'الموقع', 'link' => 'رابط الدفع'];

    public const DETAIL_MAX = 300;

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::QUESTIONS);
    }

    /**
     * The list as the forms draw it.
     *
     * @return list<array{key: string, text: string, label: string}>
     */
    public static function forFrontend(): array
    {
        return array_map(fn (string $key) => ['key' => $key, 'text' => self::QUESTIONS[$key][0], 'label' => self::QUESTIONS[$key][1]], self::keys());
    }

    /**
     * Validation of a form's `health` (and, for the member's own forms, her acknowledgment `health_ack`). Required: every
     * question answered. Optional: none sent, or all of them.
     *
     * @return array<string, list<string>>
     */
    public static function rules(bool $required, bool $acknowledged = false): array
    {
        $rules = ['health' => [$required ? 'required' : 'nullable', 'array']];
        foreach (self::keys() as $key) {
            $rules["health.$key"] = ['nullable', 'array'];
            $rules["health.$key.answer"] = [$required ? 'required' : 'required_with:health', 'in:yes,no'];
            $rules["health.$key.detail"] = ['nullable', 'string', 'max:'.self::DETAIL_MAX, "required_if:health.$key.answer,yes"];
        }
        $rules['health_notes'] = ['nullable', 'string', 'max:2000'];
        if ($acknowledged) {
            $rules['health_ack'] = ['accepted'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        $messages = [
            'health.required' => __('أجيبي عن الأسئلة الصحية.'),
            'health_ack.accepted' => __('أكّدي صحة المعلومات الصحية.'),
        ];
        foreach (self::keys() as $key) {
            $messages["health.$key.answer.required"] = __('أجيبي بنعم أو لا.');
            $messages["health.$key.answer.required_with"] = __('أجيبي بنعم أو لا.');
            $messages["health.$key.answer.in"] = __('أجيبي بنعم أو لا.');
            $messages["health.$key.detail.required_if"] = __('اكتبي التفاصيل باختصار.');
            $messages["health.$key.detail.max"] = __('التفاصيل أطول من اللازم.');
        }

        return $messages;
    }

    /**
     * The answers as they are kept: every question, «yes» or «no», a detail only with «yes».
     *
     * @param  array<string, mixed>  $health
     * @return array<string, array{answer: string, detail: string|null}>
     */
    public static function normalize(array $health): array
    {
        $answers = [];
        foreach (self::keys() as $key) {
            $answer = ($health[$key]['answer'] ?? null) === 'yes' ? 'yes' : 'no';
            $detail = $answer === 'yes' ? trim((string) ($health[$key]['detail'] ?? '')) : '';
            $answers[$key] = ['answer' => $answer, 'detail' => $detail !== '' ? $detail : null];
        }

        return $answers;
    }

    /**
     * Records her answers (and, when given, her other health notes) on the member, saying where. Answers sent unchanged
     * by a staff edit keep their date and source; she, on the website or the link, always records hers.
     *
     * @param  array<string, mixed>  $health
     */
    public static function record(Member $member, array $health, string $source, ?string $notes = null, bool $appendNotes = false): void
    {
        $answers = self::normalize($health);
        if ($source === 'reception' && $member->health_answers === $answers && $notes === null) {
            return;
        }
        $member->forceFill(['health_answers' => $answers, 'health_answered_at' => now(), 'health_source' => $source]);
        $notes = $notes !== null ? trim($notes) : null;
        if ($notes !== null && $notes !== '') {
            // Her own words from the link are added to what the club already noted, never written over it.
            $member->health_notes = $appendNotes && filled($member->health_notes) && $member->health_notes !== $notes
                ? $member->health_notes."\n".$notes
                : $notes;
        }
        $member->save();
    }

    /** @param  array<string, mixed>|null  $answers */
    public static function anyYes(?array $answers): bool
    {
        return collect($answers ?? [])->contains(fn ($a) => ($a['answer'] ?? null) === 'yes');
    }

    /**
     * Her answers as her file shows them (whoever sees her health notes): each question's label, the answer and its
     * detail, whether any is «نعم», when and where she answered. Null: never answered.
     *
     * @return array<string, mixed>|null
     */
    public static function present(Member $member): ?array
    {
        $answers = $member->health_answers;
        if (! is_array($answers) || $answers === []) {
            return null;
        }

        return [
            'answers' => array_map(fn (string $key) => [
                'key' => $key, 'label' => self::QUESTIONS[$key][1],
                'answer' => $answers[$key]['answer'] ?? null, 'detail' => $answers[$key]['detail'] ?? null,
            ], self::keys()),
            'any_yes' => self::anyYes($answers),
            'answered_at' => $member->health_answered_at?->format('Y-m-d H:i'),
            'source' => $member->health_source,
            'source_label' => self::SOURCES[$member->health_source] ?? null,
        ];
    }
}
