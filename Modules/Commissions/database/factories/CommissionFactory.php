<?php

namespace Modules\Commissions\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Models\Commission;
use Modules\Orders\Models\OrderItem;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Referrals\Models\ReferralLink;
use Modules\Resellers\Models\ResellerProfile;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Commission>
 */
class CommissionFactory extends Factory
{
    protected $model = Commission::class;

    public function definition(): array
    {
        return [
            'order_item_id' => OrderItem::factory(),
            'reseller_profile_id' => ResellerProfile::factory(),
            'referral_link_id' => ReferralLink::factory(),
            'referral_attribution_id' => ReferralAttribution::factory(),
            'currency' => 'YER',
            'quantity' => 1,
            'unit_amount' => '100.00',
            'gross_amount' => '100.00',
            'returned_quantity' => 0,
            'reversed_amount' => 0,
            'net_amount' => '100.00',
            'paid_amount' => 0,
            'status' => CommissionStatus::cases()[0],
            'review_hold' => false,
            'review_hold_reason' => null,
            'pending_at' => now(),
            'approved_at' => null,
            'available_at' => null,
            'paid_at' => null,
            'cancelled_at' => null,
            'reversed_at' => null,
        ];
    }
}
