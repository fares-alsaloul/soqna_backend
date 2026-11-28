<?php

namespace Modules\Catalog\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Catalog\Enums\ProductImportStatus;
use Modules\Catalog\Models\ProductImport;
use Modules\Files\Models\PrivateFile;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ProductImport>
 */
class ProductImportFactory extends Factory
{
    protected $model = ProductImport::class;

    public function definition(): array
    {
        return [
            'file_id' => PrivateFile::factory(),
            'status' => ProductImportStatus::cases()[0],
            'total_rows' => 0,
            'success_rows' => 0,
            'failed_rows' => 0,
            'created_by' => User::factory(),
            'started_at' => null,
            'finished_at' => null,
        ];
    }
}
