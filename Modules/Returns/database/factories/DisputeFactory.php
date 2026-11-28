<?php

namespace Modules\Returns\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Orders\Models\Order;
use Modules\Returns\Enums\DisputeDisputeType;
use Modules\Returns\Enums\DisputeStatus;
use Modules\Returns\Models\Dispute;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Dispute>
 */
class DisputeFactory extends Factory
{
    protected $model = Dispute::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'order_item_id' => null,
            'dispute_type' => DisputeDisputeType::cases()[0],
            'status' => DisputeStatus::cases()[0],
            'notes' => null,
            'opened_by' => User::factory(),
            'opened_at' => now(),
            'closed_by' => null,
            'closed_at' => null,
            'resolution' => null,
        ];
    }
}
