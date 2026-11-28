<?php

namespace Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Database\Factories\CategoryTranslationFactory;
use Modules\Settings\Models\Language;

/** Table `category_translations` (docs/database/data-dictionary.md). Owned by the Catalog module. */
class CategoryTranslation extends Model
{
    /** @use HasFactory<CategoryTranslationFactory> */
    use HasFactory;

    protected $table = 'category_translations';

    public $timestamps = false;

    protected $fillable = ['category_id', 'locale', 'name', 'description'];

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id', 'id');
    }

    /** @return BelongsTo<Language, $this> */
    public function localeRecord(): BelongsTo
    {
        return $this->belongsTo(Language::class, 'locale', 'code');
    }

    protected static function newFactory(): CategoryTranslationFactory
    {
        return CategoryTranslationFactory::new();
    }
}
