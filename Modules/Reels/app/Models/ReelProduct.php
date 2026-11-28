<?php

namespace Modules\Reels\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Modules\Catalog\Models\Product;
use Modules\Reels\Database\Factories\ReelProductFactory;

/** Table `reel_products` (docs/database/data-dictionary.md). Owned by the Reels module. */
class ReelProduct extends Pivot
{
    /** @use HasFactory<ReelProductFactory> */
    use HasFactory;

    protected $table = 'reel_products';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['reel_id', 'product_id', 'is_primary'];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
        ];
    }

    /** @return BelongsTo<Reel, $this> */
    public function reel(): BelongsTo
    {
        return $this->belongsTo(Reel::class, 'reel_id', 'id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    protected static function newFactory(): ReelProductFactory
    {
        return ReelProductFactory::new();
    }
}
