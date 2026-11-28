<?php

namespace Modules\Wallet\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType;
use Modules\Wallet\Models\ResellerWallet;
use Modules\Wallet\Models\ResellerWalletTransaction;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ResellerWalletTransaction>
 */
class ResellerWalletTransactionFactory extends Factory
{
    protected $model = ResellerWalletTransaction::class;

    public function definition(): array
    {
        return [
            'wallet_id' => ResellerWallet::factory(),
            'entry_type' => ResellerWalletTransactionEntryType::cases()[0],
            'from_bucket' => null,
            'to_bucket' => 'pending',
            'amount' => '100.00',
            'currency' => 'YER',
            'commission_id' => null,
            'payout_request_id' => null,
            'reversal_of_id' => null,
            'idempotency_key' => fake()->unique()->lexify(str_repeat('?', 12)),
            'note' => null,
            'created_by' => null,
        ];
    }
}
