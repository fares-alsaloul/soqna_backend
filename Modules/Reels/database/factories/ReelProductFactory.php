<?php

namespace Modules\Reels\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Reels\Models\Reel;
use Modules\Reels\Models\ReelProduct;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReelProduct>
 */
class ReelProductFactory extends Factory
{
    protected $model = ReelProduct::class;

    public function definition(): array
    {
        return [
            'reel_id' => Reel::factory(),
            'product_id' => Product::factory(),
            'is_primary' => false,
        ];
    }
}
