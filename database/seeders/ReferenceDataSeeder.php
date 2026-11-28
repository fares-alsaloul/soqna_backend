<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Currency\Database\Seeders\CurrencySeeder;
use Modules\Settings\Database\Seeders\LanguageSeeder;

/**
 * Reference rows that other tables point to (users.preferred_locale, every currency column).
 * Seeded first in every environment, including tests.
 */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            LanguageSeeder::class,
            CurrencySeeder::class,
        ]);
    }
}
