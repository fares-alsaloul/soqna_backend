<?php

namespace Modules\Payouts\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payouts\Models\PayoutPayment;
use Modules\Payouts\Models\PayoutRequest;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PayoutPayment>
 */
class PayoutPaymentFactory extends Factory
{
    protected $model = PayoutPayment::class;

    public function definition(): array
    {
        return [
            'payout_request_id' => PayoutRequest::factory(),
            'reference_number' => fake()->lexify(str_repeat('?', 12)),
            'proof_file_id' => null,
            'currency' => 'YER',
            'paid_amount' => '100.00',
            'paid_by' => User::factory(),
            'paid_at' => now(),
        ];
    }
}
