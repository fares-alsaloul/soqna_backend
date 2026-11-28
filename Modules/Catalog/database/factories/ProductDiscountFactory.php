<?php

namespace Modules\Catalog\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductDiscount;

/**
 * Minimal valid row for tests (D-165). Real discounts are saved through ProductDiscountService.
 *
 * @extends Factory<ProductDiscount>
 */
class ProductDiscountFactory extends Factory
{
    protected $model = ProductDiscount::class;

    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'sale_amount_yer' => '90.00',
            'starts_at' => now(),
            'ends_at' => null,
            'created_by' => null,
        ];
    }
}
