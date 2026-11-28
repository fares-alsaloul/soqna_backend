<?php

namespace Modules\Auth\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Auth\Models\Role;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    protected $model = Role::class;

    public function definition(): array
    {
        return [
            'code' => fake()->unique()->lexify(str_repeat('?', 12)),
            'name' => fake()->lexify(str_repeat('?', 12)),
            'description' => null,
            'is_system' => false,
        ];
    }
}
