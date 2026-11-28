<?php

namespace Modules\Payments\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentStatusHistory;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PaymentStatusHistory>
 */
class PaymentStatusHistoryFactory extends Factory
{
    protected $model = PaymentStatusHistory::class;

    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory(),
            'from_status' => null,
            'to_status' => fake()->lexify(str_repeat('?', 12)),
            'actor_id' => null,
            'attempt_id' => null,
            'reason' => null,
        ];
    }
}
