<?php

namespace Modules\Shipping\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Orders\Models\Order;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Models\Shipment;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Shipment>
 */
class ShipmentFactory extends Factory
{
    protected $model = Shipment::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'warehouse_id' => null,
            'status' => ShipmentStatus::cases()[0],
            'tracking_number' => null,
            'shipped_at' => null,
            'delivered_at' => null,
        ];
    }
}
