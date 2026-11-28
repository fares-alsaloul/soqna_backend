<?php

namespace Modules\SpecialRequests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Models\SpecialRequestStatusHistory;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<SpecialRequestStatusHistory>
 */
class SpecialRequestStatusHistoryFactory extends Factory
{
    protected $model = SpecialRequestStatusHistory::class;

    public function definition(): array
    {
        return [
            'special_request_id' => SpecialRequest::factory(),
            'from_status' => null,
            'to_status' => fake()->lexify(str_repeat('?', 12)),
            'actor_id' => null,
            'note' => null,
        ];
    }
}
