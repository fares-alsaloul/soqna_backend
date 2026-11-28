<?php

namespace Modules\Files\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Files\Enums\PrivateFilePurpose;
use Modules\Files\Models\PrivateFile;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<PrivateFile>
 */
class PrivateFileFactory extends Factory
{
    protected $model = PrivateFile::class;

    public function definition(): array
    {
        return [
            'purpose' => PrivateFilePurpose::cases()[0],
            'disk' => fake()->lexify(str_repeat('?', 12)),
            'path' => fake()->lexify(str_repeat('?', 12)),
            'original_name' => null,
            'mime_type' => fake()->lexify(str_repeat('?', 12)),
            'size_bytes' => 1,
            'sha256' => hash('sha256', fake()->uuid()),
            'uploaded_by' => null,
            'delete_after' => null,
            'purged_at' => null,
        ];
    }
}
