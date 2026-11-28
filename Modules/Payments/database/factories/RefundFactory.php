<?php

namespace Modules\Payments\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payments\Enums\RefundMethod;
use Modules\Payments\Enums\RefundStatus;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Refund>
 */
class RefundFactory extends Factory
{
    protected $model = Refund::class;

    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory(),
            'return_id' => null,
            'currency' => 'YER',
            'amount' => '100.00',
            'method' => RefundMethod::cases()[0],
            'status' => RefundStatus::cases()[0],
            'reference_number' => null,
            'proof_file_id' => null,
            'processed_by' => null,
            'processed_at' => null,
            'notes' => null,
            'idempotency_key' => fake()->unique()->lexify(str_repeat('?', 12)),
        ];
    }
}
