<?php

namespace Modules\Users\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Users\Enums\DeviceTokenPlatform;
use Modules\Users\Models\DeviceToken;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<DeviceToken>
 */
class DeviceTokenFactory extends Factory
{
    protected $model = DeviceToken::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'token' => fake()->unique()->lexify(str_repeat('?', 12)),
            'platform' => DeviceTokenPlatform::cases()[0],
            'last_used_at' => null,
        ];
    }
}
