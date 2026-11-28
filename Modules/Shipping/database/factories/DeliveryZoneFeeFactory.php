<?php

namespace Modules\Shipping\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Models\DeliveryZoneFee;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<DeliveryZoneFee>
 */
class DeliveryZoneFeeFactory extends Factory
{
    protected $model = DeliveryZoneFee::class;

    public function definition(): array
    {
        return [
            'delivery_zone_id' => DeliveryZone::factory(),
            'currency' => 'YER',
            'amount' => '100.00',
            'starts_at' => now(),
            'created_by' => null,
        ];
    }
}
