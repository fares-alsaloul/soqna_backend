<?php

namespace Modules\Reviews\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Orders\Models\OrderItem;
use Modules\Reviews\Enums\ProductReviewStatus;
use Modules\Reviews\Models\ProductReview;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ProductReview>
 */
class ProductReviewFactory extends Factory
{
    protected $model = ProductReview::class;

    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'user_id' => User::factory(),
            'order_item_id' => OrderItem::factory(),
            'rating' => 1,
            'comment' => null,
            'status' => ProductReviewStatus::cases()[0],
        ];
    }
}
