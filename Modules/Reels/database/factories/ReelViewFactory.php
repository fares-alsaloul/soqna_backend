<?php

namespace Modules\Reels\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Reels\Models\Reel;
use Modules\Reels\Models\ReelView;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReelView>
 */
class ReelViewFactory extends Factory
{
    protected $model = ReelView::class;

    public function definition(): array
    {
        return [
            'reel_id' => Reel::factory(),
            'user_id' => null,
            'visitor_id' => null,
            'viewed_at' => now(),
        ];
    }
}
