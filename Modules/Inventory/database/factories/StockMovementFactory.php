<?php

namespace Modules\Inventory\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Enums\StockMovementMovementType;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Warehouse;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<StockMovement>
 */
class StockMovementFactory extends Factory
{
    protected $model = StockMovement::class;

    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'warehouse_id' => Warehouse::factory(),
            'movement_type' => StockMovementMovementType::cases()[0],
            'quantity' => 1,
            'on_hand_after' => 1,
            'reserved_after' => 0,
            'reference_type' => null,
            'reference_id' => null,
            'note' => null,
            'created_by' => null,
        ];
    }
}
