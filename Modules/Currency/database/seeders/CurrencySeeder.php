<?php

namespace Modules\Currency\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Currency\Models\Currency;

/**
 * YER, SAR and USD (D-16, D-M14). Decimal places from D-27 (c): YER whole numbers, SAR and USD two places.
 */
class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        $currencies = [
            ['code' => 'YER', 'name' => 'ريال يمني', 'symbol' => 'ر.ي', 'decimal_places' => 0, 'is_active' => true],
            ['code' => 'SAR', 'name' => 'ريال سعودي', 'symbol' => 'ر.س', 'decimal_places' => 2, 'is_active' => true],
            ['code' => 'USD', 'name' => 'دولار أمريكي', 'symbol' => '$', 'decimal_places' => 2, 'is_active' => true],
        ];

        foreach ($currencies as $currency) {
            Currency::query()->updateOrCreate(['code' => $currency['code']], $currency);
        }
    }
}
