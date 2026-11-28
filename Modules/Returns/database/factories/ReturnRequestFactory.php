<?php

namespace Modules\Returns\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Orders\Models\Order;
use Modules\Returns\Enums\ReturnRequestCostBearer;
use Modules\Returns\Enums\ReturnRequestReasonType;
use Modules\Returns\Enums\ReturnRequestStatus;
use Modules\Returns\Models\ReturnRequest;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReturnRequest>
 */
class ReturnRequestFactory extends Factory
{
    protected $model = ReturnRequest::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'status' => ReturnRequestStatus::cases()[0],
            'reason_type' => ReturnRequestReasonType::cases()[0],
            'cost_bearer' => ReturnRequestCostBearer::cases()[0],
            'notes' => null,
            'created_by' => User::factory(),
            'decided_by' => null,
            'decided_at' => null,
            'rejection_reason' => null,
        ];
    }
}
