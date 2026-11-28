<?php

namespace Modules\Auth\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Auth\Enums\OtpCodePurpose;
use Modules\Auth\Models\OtpCode;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<OtpCode>
 */
class OtpCodeFactory extends Factory
{
    protected $model = OtpCode::class;

    public function definition(): array
    {
        return [
            'phone' => '+9677'.fake()->numerify('########'),
            'purpose' => OtpCodePurpose::cases()[0],
            'code_hash' => fake()->lexify(str_repeat('?', 12)),
            'attempts' => 0,
            'expires_at' => now(),
            'consumed_at' => null,
        ];
    }
}
