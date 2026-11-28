<?php

namespace Modules\Settings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Settings\Enums\LanguageDirection;
use Modules\Settings\Models\Language;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Language>
 */
class LanguageFactory extends Factory
{
    protected $model = Language::class;

    public function definition(): array
    {
        return [
            'code' => fake()->lexify(str_repeat('?', 8)),
            'name' => fake()->lexify(str_repeat('?', 12)),
            'native_name' => fake()->lexify(str_repeat('?', 12)),
            'direction' => LanguageDirection::cases()[0],
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}
