<?php

namespace Modules\Users\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Modules\Catalog\Models\Product;
use Modules\Users\Database\Factories\FavoriteFactory;

/** Table `favorites` (docs/database/data-dictionary.md). Owned by the Users module. */
class Favorite extends Pivot
{
    /** @use HasFactory<FavoriteFactory> */
    use HasFactory;

    protected $table = 'favorites';

    public $incrementing = false;

    public const UPDATED_AT = null;

    /** This pivot table has created_at only; a Pivot otherwise inherits its parent model's updated_at column. */
    public function getUpdatedAtColumn(): ?string
    {
        return null;
    }

    protected $fillable = ['user_id', 'product_id'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    protected static function newFactory(): FavoriteFactory
    {
        return FavoriteFactory::new();
    }
}
