<?php

namespace Modules\Payments\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Models\PaymentReceivingWalletCurrency;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PaymentReceivingWalletCurrency>
 */
class PaymentReceivingWalletCurrencyFactory extends Factory
{
    protected $model = PaymentReceivingWalletCurrency::class;

    public function definition(): array
    {
        return [
            'wallet_id' => PaymentReceivingWallet::factory(),
            'currency' => 'YER',
        ];
    }
}
