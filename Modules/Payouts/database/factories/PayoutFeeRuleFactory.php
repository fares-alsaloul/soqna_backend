<?php

namespace Modules\Payouts\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payouts\Enums\PayoutFeeRuleFeeType;
use Modules\Payouts\Enums\PayoutFeeRuleMethodType;
use Modules\Payouts\Models\PayoutFeeRule;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PayoutFeeRule>
 */
class PayoutFeeRuleFactory extends Factory
{
    protected $model = PayoutFeeRule::class;

    public function definition(): array
    {
        return [
            'method_type' => PayoutFeeRuleMethodType::cases()[0],
            'currency' => 'YER',
            'fee_type' => PayoutFeeRuleFeeType::cases()[0],
            'fee_value' => '100.00',
            'min_amount' => null,
            'starts_at' => now(),
            'created_by' => User::factory(),
        ];
    }
}
