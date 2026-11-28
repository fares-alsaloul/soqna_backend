<?php

namespace Modules\Orders\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderAddressSnapshot;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<OrderAddressSnapshot>
 */
class OrderAddressSnapshotFactory extends Factory
{
    protected $model = OrderAddressSnapshot::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'recipient_name' => fake()->lexify(str_repeat('?', 12)),
            'phone' => '+9677'.fake()->numerify('########'),
            'city' => fake()->lexify(str_repeat('?', 12)),
            'area' => fake()->lexify(str_repeat('?', 12)),
            'address_line' => fake()->lexify(str_repeat('?', 12)),
            'landmark' => null,
            'latitude' => null,
            'longitude' => null,
        ];
    }
}
