<?php

namespace Modules\Referrals\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Enums\ReferralAttributionStatus;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Referrals\Models\ReferralClick;
use Modules\Referrals\Models\ReferralLink;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReferralAttribution>
 */
class ReferralAttributionFactory extends Factory
{
    protected $model = ReferralAttribution::class;

    public function definition(): array
    {
        return [
            'visitor_id' => null,
            'user_id' => User::factory(), // visitor or user is required
            'product_id' => Product::factory(),
            'referral_link_id' => ReferralLink::factory(),
            'click_id' => ReferralClick::factory(),
            'status' => ReferralAttributionStatus::cases()[0],
            'attributed_at' => now(),
            'expires_at' => null,
            'replaced_by_id' => null,
            'user_linked_at' => null,
        ];
    }
}
