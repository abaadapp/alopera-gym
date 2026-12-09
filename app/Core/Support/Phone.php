<?php

namespace App\Core\Support;

/**
 * Phone numbers are stored as international digits without "+" (96891234567),
 * which is also the format the WhatsApp Cloud API expects.
 */
final class Phone
{
    public const DEFAULT_COUNTRY_CODE = '968';

    /** The message for a phone that is not one (Phone::rule), Arabic: the website's callers translate it. */
    public const INVALID = 'رقم الهاتف غير صحيح.';

    /** The message for a member's own number that is not a mobile (Phone::mobileRule in MemberService and the website). */
    public const INVALID_MOBILE = 'رقم الهاتف غير صحيح. اكتب رقم جوال، مثل 9XXXXXXX أو ‎+968 9XXX XXXX.';

    public static function normalize(?string $phone, string $countryCode = self::DEFAULT_COUNTRY_CODE): string
    {
        // Arabic-Indic and Persian digits typed on phone keyboards
        $phone = strtr((string) $phone, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        // A local Omani number (8 digits) gets the country code.
        if (strlen($digits) === 8 && $countryCode === self::DEFAULT_COUNTRY_CODE) {
            $digits = $countryCode.$digits;
        }

        return $digits;
    }

    /**
     * Whether a normalized number has the shape of a mobile WhatsApp can reach: an Omani mobile (968, then 7 or 9 and
     * seven more digits; typed as 9XXXXXXX, +968…, 00968… or with Arabic digits) or another country's number in
     * international form (8 to 15 digits). The shape only: it says nothing about an account on WhatsApp, which only
     * a message from the number proves (GiftWhatsApp).
     */
    public static function isMobile(string $normalized): bool
    {
        if (str_starts_with($normalized, self::DEFAULT_COUNTRY_CODE)) {
            return (bool) preg_match('/^968[79]\d{7}$/', $normalized);
        }

        return (bool) preg_match('/^[1-9]\d{7,14}$/', $normalized);
    }

    /**
     * Whether a normalized number can be a phone at all: 8 to 15 digits (an Omani number is 11 with its code, E.164 allows
     * 15). A landline passes; «--------» or «abc», which normalize to nothing, do not.
     */
    public static function isValid(string $normalized): bool
    {
        return (bool) preg_match('/^\d{8,15}$/', $normalized);
    }

    /**
     * A validation rule for any phone typed in a form (a landline too), checked as it will be stored: written with
     * digits, spaces, «+», «-», «.» or brackets only, and 8 to 15 digits once normalized. Arabic message: the caller
     * translates it on the website.
     */
    public static function rule(string $message = self::INVALID): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($message) {
            if (! self::typed($value) || ! self::isValid(self::normalize($value))) {
                $fail($message);
            }
        };
    }

    /** A validation rule for a WhatsApp number typed in a form, with the message to show (Arabic, the caller translates). */
    public static function mobileRule(string $message = self::INVALID_MOBILE): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($message) {
            if (! self::typed($value) || ! self::isMobile(self::normalize($value))) {
                $fail($message);
            }
        };
    }

    /**
     * Typed as a phone is: a short string of digits (Latin, Arabic-Indic or Persian) and the signs people put between
     * them, with the invisible direction marks a number copied from a phone's contacts carries.
     */
    private static function typed(mixed $value): bool
    {
        return is_string($value) && mb_strlen($value) <= 32
            && (bool) preg_match('/^[0-9٠-٩۰-۹+\s\x{00A0}().\-\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+$/u', $value);
    }

    public static function display(?string $phone): string
    {
        // One plus, whatever was stored (an employee's number was kept as typed, «+968…», before it was normalized).
        $digits = ltrim(trim((string) $phone), '+');

        return str_starts_with($digits, self::DEFAULT_COUNTRY_CODE) && strlen($digits) === 11
            ? '+968 '.substr($digits, 3, 4).' '.substr($digits, 7)
            : ($digits !== '' ? '+'.$digits : '');
    }
}
