<?php

namespace Modules\Users\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Users\Models\Address;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Address>
 */
class AddressFactory extends Factory
{
    protected $model = Address::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'label' => null,
            'recipient_name' => fake()->lexify(str_repeat('?', 12)),
            'phone' => '+9677'.fake()->numerify('########'),
            'delivery_zone_id' => DeliveryZone::factory(),
            'address_line' => fake()->lexify(str_repeat('?', 12)),
            'landmark' => null,
            'latitude' => null,
            'longitude' => null,
            'is_default' => false,
            'is_active' => true,
        ];
    }
}
