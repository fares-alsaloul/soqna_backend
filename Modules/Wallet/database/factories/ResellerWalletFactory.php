<?php

namespace Modules\Wallet\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Models\ResellerWallet;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ResellerWallet>
 */
class ResellerWalletFactory extends Factory
{
    protected $model = ResellerWallet::class;

    public function definition(): array
    {
        return [
            'reseller_profile_id' => ResellerProfile::factory(),
            'currency' => 'YER',
            'pending_balance' => 0,
            'approved_balance' => 0,
            'available_balance' => 0,
            'reserved_balance' => 0,
        ];
    }
}
