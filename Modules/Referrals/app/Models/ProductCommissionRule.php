<?php

namespace Modules\Referrals\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Database\Factories\ProductCommissionRuleFactory;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType;

/** Table `product_commission_rules` (docs/database/data-dictionary.md). Owned by the Referrals module. */
class ProductCommissionRule extends Model
{
    /** @use HasFactory<ProductCommissionRuleFactory> */
    use HasFactory;

    protected $table = 'product_commission_rules';

    public const UPDATED_AT = null;

    protected $fillable = ['product_id', 'version', 'commission_type', 'base_amount_yer', 'rate_percent', 'starts_at', 'ends_at', 'is_active', 'superseded_at'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'commission_type' => ProductCommissionRuleCommissionType::class,
            'base_amount_yer' => 'decimal:2',
            'rate_percent' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
            'superseded_at' => 'datetime',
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

    protected static function newFactory(): ProductCommissionRuleFactory
    {
        return ProductCommissionRuleFactory::new();
    }
}
