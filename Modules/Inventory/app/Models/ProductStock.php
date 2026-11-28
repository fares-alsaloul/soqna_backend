<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Database\Factories\ProductStockFactory;

/** Table `product_stock` (docs/database/data-dictionary.md). Owned by the Inventory module. */
class ProductStock extends Pivot
{
    /** @use HasFactory<ProductStockFactory> */
    use HasFactory;

    protected $table = 'product_stock';

    public $incrementing = false;

    public const CREATED_AT = null;

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'integer',
            'quantity_reserved' => 'integer',
            'reorder_level' => 'integer',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'id');
    }

    protected static function newFactory(): ProductStockFactory
    {
        return ProductStockFactory::new();
    }
}
