<?php

namespace Modules\Referrals\Services;

/**
 * Short codes for typing a referral by hand (D-12, D-39): "SQ-" and 5 characters, e.g. SQ-7KD4P.
 *
 * The alphabet leaves out look-alike characters (0/O, 1/I/L) so a code read aloud or from a screenshot is typed
 * correctly: 31 characters, 31^5 ≈ 28.6 million codes. Guessing is limited by referrals.code_attempts_per_hour.
 * The exact alphabet and length are a technical choice awaiting the owner's approval (docs/architecture/06-links.md).
 */
class ShortCodeGenerator
{
    public const PREFIX = 'SQ-';

    public const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public const LENGTH = 5;

    public function generate(): string
    {
        $code = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return self::PREFIX.$code;
    }

    /** Normalises what a person typed: case, spaces, a missing prefix, and look-alikes (O→0 is not in the alphabet). */
    public static function normalize(string $input): string
    {
        $code = strtoupper((string) preg_replace('/[\s\-_]+/', '', $input));
        if (str_starts_with($code, 'SQ')) {
            $code = substr($code, 2);
        }

        return self::PREFIX.$code;
    }
}
