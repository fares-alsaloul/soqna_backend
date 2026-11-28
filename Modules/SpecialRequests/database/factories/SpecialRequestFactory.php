<?php

namespace Modules\SpecialRequests\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\SpecialRequests\Enums\SpecialRequestStatus;
use Modules\SpecialRequests\Models\SpecialRequest;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<SpecialRequest>
 */
class SpecialRequestFactory extends Factory
{
    protected $model = SpecialRequest::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'description' => fake()->lexify(str_repeat('?', 12)),
            'status' => SpecialRequestStatus::cases()[0],
            'assigned_to' => null,
            'product_id' => null,
        ];
    }
}
