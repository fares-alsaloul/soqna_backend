<?php

namespace Modules\Catalog\Models;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Database\Factories\ProductDiscountFactory;

/**
 * Table `product_discounts` (D-165): a lower YER price for a period. In force from starts_at until
 * ends_at or stopped_at, whichever comes first. Applies only while it is below the regular price.
 */
class ProductDiscount extends Model
{
    /** @use HasFactory<ProductDiscountFactory> */
    use HasFactory;

    protected $table = 'product_discounts';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'sale_amount_yer' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'stopped_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /** When it stops applying (the earlier of its end and an early stop), or null. */
    public function endsAt(): ?CarbonInterface
    {
        $ends = $this->ends_at;
        $stopped = $this->stopped_at;
        if ($ends === null) {
            return $stopped;
        }

        return $stopped !== null && $stopped->lessThan($ends) ? $stopped : $ends;
    }

    protected static function newFactory(): ProductDiscountFactory
    {
        return ProductDiscountFactory::new();
    }
}
