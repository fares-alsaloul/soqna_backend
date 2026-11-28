<?php

namespace Modules\Settings\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Settings\Models\Language;

/**
 * Languages of the first release: Arabic (default, RTL) and English (D-88).
 * French and Turkish are planned later; adding them is a new row here plus lang files.
 */
class LanguageSeeder extends Seeder
{
    public function run(): void
    {
        $languages = [
            ['code' => 'ar', 'name' => 'Arabic', 'native_name' => 'العربية', 'direction' => 'rtl', 'is_active' => true, 'sort_order' => 1],
            ['code' => 'en', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'is_active' => true, 'sort_order' => 2],
        ];

        foreach ($languages as $language) {
            Language::query()->updateOrCreate(['code' => $language['code']], $language);
        }
    }
}
