<?php

namespace Modules\Payouts\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payouts\Enums\CurrencyConversionFeeRuleFeeType;
use Modules\Payouts\Models\CurrencyConversionFeeRule;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<CurrencyConversionFeeRule>
 */
class CurrencyConversionFeeRuleFactory extends Factory
{
    protected $model = CurrencyConversionFeeRule::class;

    public function definition(): array
    {
        return [
            'from_currency' => 'YER',
            'to_currency' => 'SAR',
            'fee_type' => CurrencyConversionFeeRuleFeeType::cases()[0],
            'fee_value' => '10.0000',
            'starts_at' => now(),
            'created_by' => User::factory(),
        ];
    }
}
