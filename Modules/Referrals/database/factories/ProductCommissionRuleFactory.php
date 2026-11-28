<?php

namespace Modules\Referrals\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType;
use Modules\Referrals\Models\ProductCommissionRule;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ProductCommissionRule>
 */
class ProductCommissionRuleFactory extends Factory
{
    protected $model = ProductCommissionRule::class;

    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'version' => 1,
            'commission_type' => ProductCommissionRuleCommissionType::cases()[0],
            'base_amount_yer' => '2500.00', // fixed type: exactly one of base_amount_yer / rate_percent (D-89)
            'rate_percent' => null,
            'starts_at' => null,
            'ends_at' => null,
            'is_active' => true,
            'superseded_at' => null,
            'created_by' => User::factory(),
        ];
    }

    /** Percentage commission on (price − discount), delivery excluded (D-90). */
    public function percentage(string $rate = '5.00'): static
    {
        return $this->state(fn (array $attributes) => [
            'commission_type' => ProductCommissionRuleCommissionType::Percentage,
            'base_amount_yer' => null,
            'rate_percent' => $rate,
        ]);
    }
}
