<?php

namespace Modules\Referrals\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Referrals\Models\ReferralVisitor;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReferralVisitor>
 */
class ReferralVisitorFactory extends Factory
{
    protected $model = ReferralVisitor::class;

    public function definition(): array
    {
        return [
            'token_hash' => hash('sha256', fake()->unique()->uuid()),
            'user_id' => null,
            'linked_at' => null,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ];
    }
}
