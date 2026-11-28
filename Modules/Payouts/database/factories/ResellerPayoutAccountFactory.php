<?php

namespace Modules\Payouts\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Payouts\Enums\ResellerPayoutAccountMethodType;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Resellers\Models\ResellerProfile;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ResellerPayoutAccount>
 */
class ResellerPayoutAccountFactory extends Factory
{
    protected $model = ResellerPayoutAccount::class;

    public function definition(): array
    {
        return [
            'reseller_profile_id' => ResellerProfile::factory(),
            'method_type' => ResellerPayoutAccountMethodType::cases()[0],
            'method_name' => fake()->lexify(str_repeat('?', 12)),
            'account_details_encrypted' => fake()->sentence(),
            'is_default' => false,
            'is_active' => true,
            'otp_verified_at' => now(),
        ];
    }
}
