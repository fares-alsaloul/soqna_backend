<?php

namespace Modules\Payments\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Files\Models\PrivateFile;
use Modules\Payments\Enums\PaymentTransferAttemptStatus;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Models\PaymentTransferAttempt;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PaymentTransferAttempt>
 */
class PaymentTransferAttemptFactory extends Factory
{
    protected $model = PaymentTransferAttempt::class;

    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory(),
            'wallet_id' => PaymentReceivingWallet::factory(),
            'wallet_type_snapshot' => fake()->lexify(str_repeat('?', 12)),
            'wallet_number_snapshot' => fake()->lexify(str_repeat('?', 12)),
            'holder_name_snapshot' => fake()->lexify(str_repeat('?', 12)),
            'reference_number' => fake()->lexify(str_repeat('?', 12)),
            'proof_file_id' => PrivateFile::factory(),
            'currency' => 'YER',
            'expected_amount' => '100.00',
            'claimed_amount' => null,
            'status' => PaymentTransferAttemptStatus::cases()[0],
            'submitted_by' => User::factory(),
            'submitted_at' => now(),
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
        ];
    }
}
