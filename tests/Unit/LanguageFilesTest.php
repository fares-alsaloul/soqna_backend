<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * P26 task 8: no missing translation key in any language, in the three systems. Arabic and English must have the
 * same keys, and no value may be empty: the backend messages (lang/ar, lang/en), the app (mobile/lib/l10n/*.arb)
 * and the admin panel (admin/messages/*.json).
 */
class LanguageFilesTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';

    /** @return array<string, mixed> */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $out += self::flatten($value, "{$prefix}{$key}.");
            } else {
                $out["{$prefix}{$key}"] = $value;
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $ar  @param  array<string, mixed>  $en */
    private function assertSameKeys(string $what, array $ar, array $en): void
    {
        $this->assertNotEmpty($ar, "{$what}: no Arabic keys");
        $this->assertSame([], array_keys(array_diff_key($en, $ar)), "{$what}: keys missing in Arabic");
        $this->assertSame([], array_keys(array_diff_key($ar, $en)), "{$what}: keys missing in English");
        $empty = array_keys(array_filter($ar + $en, fn ($v) => $v === '' || $v === null));
        $this->assertSame([], $empty, "{$what}: empty values");
    }

    public function test_backend_language_files(): void
    {
        $ar = array_map('basename', glob(self::ROOT.'/backend/lang/ar/*.php') ?: []);
        $en = array_map('basename', glob(self::ROOT.'/backend/lang/en/*.php') ?: []);
        sort($ar);
        sort($en);
        $this->assertSame($en, $ar, 'the same files in lang/ar and lang/en');

        foreach ($ar as $file) {
            $this->assertSameKeys(
                "lang/{$file}",
                self::flatten(require self::ROOT."/backend/lang/ar/{$file}"),
                self::flatten(require self::ROOT."/backend/lang/en/{$file}"),
            );
        }
    }

    public function test_app_language_files(): void
    {
        $read = fn (string $locale) => array_filter(
            json_decode((string) file_get_contents(self::ROOT."/mobile/lib/l10n/app_{$locale}.arb"), true, flags: JSON_THROW_ON_ERROR),
            fn (string $key) => ! str_starts_with($key, '@'),
            ARRAY_FILTER_USE_KEY,
        );
        $this->assertSameKeys('mobile app_*.arb', $read('ar'), $read('en'));
    }

    public function test_admin_panel_language_files(): void
    {
        $read = fn (string $locale) => self::flatten(json_decode((string) file_get_contents(self::ROOT."/admin/messages/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSameKeys('admin messages/*.json', $read('ar'), $read('en'));
    }
}
