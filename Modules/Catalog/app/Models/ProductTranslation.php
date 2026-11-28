<?php

namespace Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Database\Factories\ProductTranslationFactory;
use Modules\Settings\Models\Language;

/** Table `product_translations` (docs/database/data-dictionary.md). Owned by the Catalog module. */
class ProductTranslation extends Model
{
    /** @use HasFactory<ProductTranslationFactory> */
    use HasFactory;

    protected $table = 'product_translations';

    public $timestamps = false;

    protected $fillable = ['product_id', 'locale', 'name', 'short_description', 'description'];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    /** @return BelongsTo<Language, $this> */
    public function localeRecord(): BelongsTo
    {
        return $this->belongsTo(Language::class, 'locale', 'code');
    }

    protected static function newFactory(): ProductTranslationFactory
    {
        return ProductTranslationFactory::new();
    }
}
