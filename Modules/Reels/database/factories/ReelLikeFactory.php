<?php

namespace Modules\Reels\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Reels\Models\Reel;
use Modules\Reels\Models\ReelLike;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReelLike>
 */
class ReelLikeFactory extends Factory
{
    protected $model = ReelLike::class;

    public function definition(): array
    {
        return [
            'reel_id' => Reel::factory(),
            'user_id' => User::factory(),
        ];
    }
}
