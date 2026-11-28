<?php

namespace Modules\Referrals\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Referrals\Models\ProductCommissionRule;
use Modules\Referrals\Models\ProductCommissionRuleAmount;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ProductCommissionRuleAmount>
 */
class ProductCommissionRuleAmountFactory extends Factory
{
    protected $model = ProductCommissionRuleAmount::class;

    public function definition(): array
    {
        return [
            'rule_id' => ProductCommissionRule::factory(),
            'currency' => 'SAR', // manual amounts are for non-YER currencies only
            'amount' => '100.00',
        ];
    }
}
