<?php

namespace Modules\Catalog\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Models\ProductImport;
use Modules\Catalog\Models\ProductImportError;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ProductImportError>
 */
class ProductImportErrorFactory extends Factory
{
    protected $model = ProductImportError::class;

    public function definition(): array
    {
        return [
            'import_id' => ProductImport::factory(),
            'source_row' => 1,
            'column_name' => null,
            'message' => fake()->lexify(str_repeat('?', 12)),
        ];
    }
}
