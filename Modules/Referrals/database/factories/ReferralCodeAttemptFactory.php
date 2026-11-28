<?php

namespace Modules\Referrals\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Referrals\Models\ReferralCodeAttempt;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReferralCodeAttempt>
 */
class ReferralCodeAttemptFactory extends Factory
{
    protected $model = ReferralCodeAttempt::class;

    public function definition(): array
    {
        return [
            'visitor_id' => null,
            'user_id' => null,
            'entered_code' => fake()->lexify(str_repeat('?', 12)),
            'is_successful' => false,
            'ip_hash' => null,
        ];
    }
}
