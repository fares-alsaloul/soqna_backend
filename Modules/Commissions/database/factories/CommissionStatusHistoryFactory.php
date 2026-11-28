<?php

namespace Modules\Commissions\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Commissions\Models\Commission;
use Modules\Commissions\Models\CommissionStatusHistory;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<CommissionStatusHistory>
 */
class CommissionStatusHistoryFactory extends Factory
{
    protected $model = CommissionStatusHistory::class;

    public function definition(): array
    {
        return [
            'commission_id' => Commission::factory(),
            'from_status' => null,
            'to_status' => fake()->lexify(str_repeat('?', 12)),
            'actor_id' => null,
            'reason' => null,
            'reference_type' => null,
            'reference_id' => null,
        ];
    }
}
