<?php

namespace Modules\Settings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Settings\Models\StoreSetting;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<StoreSetting>
 */
class StoreSettingFactory extends Factory
{
    protected $model = StoreSetting::class;

    public function definition(): array
    {
        return [
            'setting_key' => fake()->lexify(str_repeat('?', 12)),
            'value' => null,
            'description' => null,
            'updated_by' => null,
        ];
    }
}
