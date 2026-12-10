<?php

namespace App\Core\Support;

/**
 * A count with its noun as Arabic says it (resources/js/lib/format.ts `arabicCount`, for the server): one and two are
 * words of their own, 3 to 10 take the plural, 11 to 99 the singular with tanween, and a round hundred the plain
 * singular — «يوم واحد»، «يومين»، «3 أيام»، «11 يومًا»، «100 يوم». Digits are Latin, as the panel writes them.
 */
final class ArabicCount
{
    /** @param array{one: string, two: string, few: string, many: string, hundred?: string} $forms */
    public static function of(int $n, array $forms): string
    {
        if ($n === 1) {
            return $forms['one'];
        }
        if ($n === 2) {
            return $forms['two'];
        }
        $tail = $n % 100;
        $noun = match (true) {
            $tail >= 3 && $tail <= 10 => $forms['few'],
            $tail >= 11 => $forms['many'],
            default => $forms['hundred'] ?? $forms['many'],
        };

        return number_format($n).' '.$noun;
    }

    /**
     * Days after a preposition («بعد 3 أيام»، «منذ يومين»), as WhatsApp texts carry them. Nothing left (zero or less):
     * «أقل من يوم».
     */
    public static function days(int $n): string
    {
        return $n <= 0 ? 'أقل من يوم' : self::of($n, ['one' => 'يوم واحد', 'two' => 'يومين', 'few' => 'أيام', 'many' => 'يومًا', 'hundred' => 'يوم']);
    }

    /** Sessions of a package: «جلسة واحدة»، «جلستان»، «8 جلسات»، «12 جلسة». */
    public static function sessions(int $n): string
    {
        return self::of($n, ['one' => 'جلسة واحدة', 'two' => 'جلستان', 'few' => 'جلسات', 'many' => 'جلسة']);
    }
}
