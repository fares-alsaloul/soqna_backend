<?php

namespace Modules\Shipping\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Shipping\Models\DeliveryZone;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<DeliveryZone>
 */
class DeliveryZoneFactory extends Factory
{
    protected $model = DeliveryZone::class;

    public function definition(): array
    {
        return [
            'city' => fake()->lexify(str_repeat('?', 12)),
            'area' => fake()->lexify(str_repeat('?', 12)),
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}
