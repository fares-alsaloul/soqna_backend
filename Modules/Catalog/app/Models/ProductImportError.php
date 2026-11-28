<?php

namespace Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Database\Factories\ProductImportErrorFactory;

/** Table `product_import_errors` (docs/database/data-dictionary.md). Owned by the Catalog module. */
class ProductImportError extends Model
{
    /** @use HasFactory<ProductImportErrorFactory> */
    use HasFactory;

    protected $table = 'product_import_errors';

    public const UPDATED_AT = null;

    protected $fillable = ['import_id', 'source_row', 'column_name', 'message'];

    protected function casts(): array
    {
        return [
            'source_row' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ProductImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(ProductImport::class, 'import_id', 'id');
    }

    protected static function newFactory(): ProductImportErrorFactory
    {
        return ProductImportErrorFactory::new();
    }
}
