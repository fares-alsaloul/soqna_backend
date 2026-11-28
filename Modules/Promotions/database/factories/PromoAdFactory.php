<?php

namespace Modules\Promotions\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Promotions\Models\PromoAd;

/** @extends Factory<PromoAd> */
class PromoAdFactory extends Factory
{
    protected $model = PromoAd::class;

    public function definition(): array
    {
        $file = 'promo/'.strtolower((string) str()->ulid());

        return [
            'name' => 'إعلان '.$this->faker->unique()->numberBetween(1, 99999),
            'image_path' => "$file.webp",
            'image_small_path' => "{$file}_small.webp",
            'image_width' => 1080,
            'image_height' => 1350,
            'link_type' => 'none',
            'audience' => 'all',
            'frequency' => 'once',
            'auto_close_seconds' => 0,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
            'priority' => 0,
        ];
    }
}
