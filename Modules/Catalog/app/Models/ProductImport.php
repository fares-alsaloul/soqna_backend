<?php

namespace Modules\Catalog\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Catalog\Database\Factories\ProductImportFactory;
use Modules\Catalog\Enums\ProductImportStatus;
use Modules\Files\Models\PrivateFile;

/** Table `product_imports` (docs/database/data-dictionary.md). Owned by the Catalog module. */
class ProductImport extends Model
{
    /** @use HasFactory<ProductImportFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'product_imports';

    public const UPDATED_AT = null;

    protected $fillable = ['file_id', 'total_rows', 'success_rows', 'failed_rows', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return [
            'status' => ProductImportStatus::class,
            'total_rows' => 'integer',
            'success_rows' => 'integer',
            'failed_rows' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PrivateFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(PrivateFile::class, 'file_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /** @return HasMany<ProductImportError, $this> */
    public function errors(): HasMany
    {
        return $this->hasMany(ProductImportError::class, 'import_id');
    }

    protected static function newFactory(): ProductImportFactory
    {
        return ProductImportFactory::new();
    }
}
