<?php

namespace Modules\Referrals\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Modules\Currency\Models\Currency;
use Modules\Referrals\Database\Factories\ProductCommissionRuleAmountFactory;

/** Table `product_commission_rule_amounts` (docs/database/data-dictionary.md). Owned by the Referrals module. */
class ProductCommissionRuleAmount extends Pivot
{
    /** @use HasFactory<ProductCommissionRuleAmountFactory> */
    use HasFactory;

    protected $table = 'product_commission_rule_amounts';

    public $incrementing = false;

    public const UPDATED_AT = null;

    /** This pivot table has created_at only; a Pivot otherwise inherits its parent model's updated_at column. */
    public function getUpdatedAtColumn(): ?string
    {
        return null;
    }

    protected $fillable = ['rule_id', 'currency', 'amount'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ProductCommissionRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(ProductCommissionRule::class, 'rule_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    protected static function newFactory(): ProductCommissionRuleAmountFactory
    {
        return ProductCommissionRuleAmountFactory::new();
    }
}
