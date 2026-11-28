<?php

namespace Modules\Payments\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payments\Models\PaymentReceivingWallet;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PaymentReceivingWallet>
 */
class PaymentReceivingWalletFactory extends Factory
{
    protected $model = PaymentReceivingWallet::class;

    public function definition(): array
    {
        return [
            'wallet_type' => fake()->lexify(str_repeat('?', 12)),
            'wallet_number' => fake()->lexify(str_repeat('?', 12)),
            'holder_name' => fake()->lexify(str_repeat('?', 12)),
            'is_active' => true,
            'sort_order' => 0,
            'created_by' => User::factory(),
            'updated_by' => null,
        ];
    }
}
