<?php

namespace Modules\Referrals\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Referrals\Enums\ReferralClickEventType;
use Modules\Referrals\Enums\ReferralClickLandingType;
use Modules\Referrals\Models\ReferralClick;
use Modules\Referrals\Models\ReferralLink;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReferralClick>
 */
class ReferralClickFactory extends Factory
{
    protected $model = ReferralClick::class;

    public function definition(): array
    {
        return [
            'referral_link_id' => ReferralLink::factory(),
            'visitor_id' => null,
            'user_id' => null,
            'event_type' => ReferralClickEventType::cases()[0],
            'landing_type' => ReferralClickLandingType::cases()[0],
            'reel_id' => null,
            'source_platform' => null,
            'utm_source' => null,
            'utm_medium' => null,
            'utm_campaign' => null,
            'referrer_url' => null,
            'ip_hash' => null,
            'user_agent_hash' => null,
            'is_bot' => false,
            'is_duplicate' => false,
            'is_qualified' => false,
        ];
    }
}
