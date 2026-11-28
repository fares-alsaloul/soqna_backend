<?php

namespace Modules\Shipping\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Models\ShipmentEvent;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ShipmentEvent>
 */
class ShipmentEventFactory extends Factory
{
    protected $model = ShipmentEvent::class;

    public function definition(): array
    {
        return [
            'shipment_id' => Shipment::factory(),
            'event_type' => fake()->lexify(str_repeat('?', 12)),
            'note' => null,
            'created_by' => null,
            'occurred_at' => now(),
        ];
    }
}
