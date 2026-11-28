<?php

namespace Modules\Reels\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Reels\Enums\ReelStatus;
use Modules\Reels\Models\Reel;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Reel>
 */
class ReelFactory extends Factory
{
    protected $model = Reel::class;

    public function definition(): array
    {
        return [
            'video_path' => fake()->lexify(str_repeat('?', 12)),
            'thumbnail_path' => null,
            'duration_seconds' => 1,
            'size_bytes' => 1,
            'status' => ReelStatus::cases()[0],
            'sort_order' => 0,
            'uploaded_by' => User::factory(),
            'published_at' => null,
        ];
    }
}
