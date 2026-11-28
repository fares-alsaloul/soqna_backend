<?php

namespace Modules\SpecialRequests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Files\Models\PrivateFile;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Models\SpecialRequestImage;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<SpecialRequestImage>
 */
class SpecialRequestImageFactory extends Factory
{
    protected $model = SpecialRequestImage::class;

    public function definition(): array
    {
        return [
            'special_request_id' => SpecialRequest::factory(),
            'file_id' => PrivateFile::factory(),
        ];
    }
}
