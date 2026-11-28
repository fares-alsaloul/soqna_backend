<?php

namespace Modules\SpecialRequests\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\SpecialRequests\Enums\SpecialRequestOfferStatus;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Models\SpecialRequestOffer;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<SpecialRequestOffer>
 */
class SpecialRequestOfferFactory extends Factory
{
    protected $model = SpecialRequestOffer::class;

    public function definition(): array
    {
        return [
            'special_request_id' => SpecialRequest::factory(),
            'price' => '100.00',
            'currency' => 'YER',
            'availability_days' => 1,
            'response_deadline_at' => now(),
            'status' => SpecialRequestOfferStatus::cases()[0],
            'created_by' => User::factory(),
            'responded_at' => null,
        ];
    }
}
