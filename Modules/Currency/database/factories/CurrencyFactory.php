<?php

namespace Modules\Currency\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Currency\Models\Currency;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Currency>
 */
class CurrencyFactory extends Factory
{
    protected $model = Currency::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->lexify(str_repeat('?', 3))),
            'name' => fake()->lexify(str_repeat('?', 12)),
            'symbol' => fake()->lexify(str_repeat('?', 8)),
            'decimal_places' => 1,
            'is_active' => true,
        ];
    }
}
