<?php

namespace Modules\Users\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Users\Models\Favorite;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Favorite>
 */
class FavoriteFactory extends Factory
{
    protected $model = Favorite::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'product_id' => Product::factory(),
        ];
    }
}
