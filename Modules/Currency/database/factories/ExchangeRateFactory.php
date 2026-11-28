<?php

namespace Modules\Currency\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Currency\Models\ExchangeRate;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ExchangeRate>
 */
class ExchangeRateFactory extends Factory
{
    protected $model = ExchangeRate::class;

    public function definition(): array
    {
        return [
            'from_currency' => 'YER',
            'to_currency' => 'SAR',
            'rate' => '0.00700000',
            'source' => fake()->lexify(str_repeat('?', 12)),
            'valid_from' => now(),
            'expires_at' => now()->addDays(7),
            'created_by' => User::factory(),
        ];
    }
}
