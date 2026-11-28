<?php

namespace Modules\Resellers\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Models\ResellerApplication;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ResellerApplication>
 */
class ResellerApplicationFactory extends Factory
{
    protected $model = ResellerApplication::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'full_name' => fake()->lexify(str_repeat('?', 12)),
            'phone' => '+9677'.fake()->numerify('########'),
            'city' => fake()->lexify(str_repeat('?', 12)),
            'email' => null,
            'marketing_channels' => [],
            'additional_info' => null,
            'id_proof_file_id' => null,
            'status' => ResellerApplicationStatus::cases()[0],
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_note' => null,
            'reapply_allowed_at' => null,
        ];
    }

    /** Approved by an admin (D-34). */
    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ResellerApplicationStatus::Approved,
            'reviewed_by' => User::factory(),
            'reviewed_at' => now(),
        ]);
    }

    /** Rejected with the required note; may reapply after the configured delay (D-34). */
    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ResellerApplicationStatus::Rejected,
            'reviewed_by' => User::factory(),
            'reviewed_at' => now(),
            'review_note' => 'Incomplete information.',
            'reapply_allowed_at' => now()->addDays(7),
        ]);
    }

    public function changesRequested(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ResellerApplicationStatus::ChangesRequested,
            'reviewed_by' => User::factory(),
            'reviewed_at' => now(),
            'review_note' => 'Please add your marketing channels.',
        ]);
    }
}
