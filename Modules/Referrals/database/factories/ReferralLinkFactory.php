<?php

namespace Modules\Referrals\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Enums\ReferralLinkStatus;
use Modules\Referrals\Models\ReferralLink;
use Modules\Resellers\Models\ResellerProfile;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReferralLink>
 */
class ReferralLinkFactory extends Factory
{
    protected $model = ReferralLink::class;

    public function definition(): array
    {
        return [
            'reseller_profile_id' => ResellerProfile::factory(),
            'product_id' => Product::factory(),
            'token' => fake()->unique()->lexify(str_repeat('?', 12)),
            'short_code' => fake()->unique()->lexify(str_repeat('?', 12)),
            'status' => ReferralLinkStatus::cases()[0],
            'disabled_by_type' => null,
            'disabled_by' => null,
            'disabled_at' => null,
            'clicks_count' => 0,
            'orders_count' => 0,
        ];
    }
}
