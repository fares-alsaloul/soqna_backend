<?php

namespace Modules\Resellers\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ResellerProfile>
 */
class ResellerProfileFactory extends Factory
{
    protected $model = ResellerProfile::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'application_id' => ResellerApplication::factory()->approved(),
            'status' => ResellerProfileStatus::cases()[0],
            'approved_at' => now(),
            'suspended_at' => null,
            'suspended_by' => null,
            'suspension_reason' => null,
        ];
    }

    /** Suspended by an admin, with the required reason (BR-014). */
    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ResellerProfileStatus::Suspended,
            'suspended_at' => now(),
            'suspended_by' => User::factory(),
            'suspension_reason' => 'Policy violation.',
        ]);
    }
}
