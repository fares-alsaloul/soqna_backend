<?php

namespace Modules\Catalog\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'sku' => fake()->unique()->lexify(str_repeat('?', 12)),
            'slug' => fake()->unique()->lexify(str_repeat('?', 12)),
            'category_id' => Category::factory(),
            'status' => ProductStatus::cases()[0],
            'created_by' => null,
        ];
    }
}
