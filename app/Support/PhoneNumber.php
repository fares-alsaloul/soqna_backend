<?php

namespace App\Support;

/**
 * Normalises phone input to E.164 (+967XXXXXXXXX) so the same number is always stored the same way.
 *
 * Accepted Yemeni inputs: 7XXXXXXXX, 07XXXXXXXX, 9677XXXXXXXX, 009677XXXXXXXX, +9677XXXXXXXX
 * (spaces, dashes and Arabic-Indic digits are allowed). Other countries must be sent with "+".
 */
final class PhoneNumber
{
    /** Yemeni mobile numbers: +967 then 9 digits starting with 7. */
    public const YEMEN_MOBILE = '/^\+9677\d{8}$/';

    public static function normalize(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $digits = strtr($input, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $hasPlus = str_starts_with(trim($digits), '+');
        $digits = preg_replace('/\D+/', '', $digits) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }

        if ($hasPlus) {
            return '+'.$digits;
        }

        // Local Yemeni forms.
        if (preg_match('/^0?(7\d{8})$/', $digits, $m)) {
            return '+967'.$m[1];
        }

        if (str_starts_with($digits, '967')) {
            return '+'.$digits;
        }

        return '+'.$digits;
    }

    public static function isYemeniMobile(?string $e164): bool
    {
        return $e164 !== null && preg_match(self::YEMEN_MOBILE, $e164) === 1;
    }

    /** Masks a number for display and logs: +967 7** *** 123. */
    public static function mask(string $e164): string
    {
        return substr($e164, 0, 5).str_repeat('*', max(0, strlen($e164) - 8)).substr($e164, -3);
    }
}
