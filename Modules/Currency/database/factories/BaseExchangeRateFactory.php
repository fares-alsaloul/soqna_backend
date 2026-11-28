<?php

namespace Modules\Currency\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Currency\Models\BaseExchangeRate;

/**
 * Minimal valid row for tests (D-163). Reference data (currencies) comes from ReferenceDataSeeder.
 * Real base rates are saved through BaseExchangeRateService, which also computes the pairs.
 *
 * @extends Factory<BaseExchangeRate>
 */
class BaseExchangeRateFactory extends Factory
{
    protected $model = BaseExchangeRate::class;

    public function definition(): array
    {
        return [
            'currency' => 'SAR',
            'yer_per_unit' => '400',
            'source' => fake()->lexify(str_repeat('?', 12)),
            'valid_from' => now(),
            'expires_at' => now()->addDays(7),
            'created_by' => User::factory(),
        ];
    }
}
