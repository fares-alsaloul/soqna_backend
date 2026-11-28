<?php

namespace Modules\Returns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Orders\Models\OrderItem;
use Modules\Returns\Models\ReturnItem;
use Modules\Returns\Models\ReturnRequest;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReturnItem>
 */
class ReturnItemFactory extends Factory
{
    protected $model = ReturnItem::class;

    public function definition(): array
    {
        return [
            'return_id' => ReturnRequest::factory(),
            'order_item_id' => OrderItem::factory(),
            'quantity' => 1,
            'condition_note' => null,
        ];
    }
}
