<?php

namespace Modules\Payments\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Orders\Models\Order;
use Modules\Payments\Enums\PaymentMethod;
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Models\Payment;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'method' => PaymentMethod::cases()[0],
            'status' => PaymentStatus::cases()[0],
            'currency' => 'YER',
            'amount' => '100.00',
            'collected_amount' => null,
            'collected_by' => null,
            'collected_at' => null,
            'paid_at' => null,
            'idempotency_key' => null,
        ];
    }
}
