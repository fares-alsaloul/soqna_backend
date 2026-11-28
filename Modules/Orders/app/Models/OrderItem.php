<?php

namespace Modules\Orders\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Catalog\Models\Product;
use Modules\Commissions\Models\Commission;
use Modules\Currency\Models\ExchangeRate;
use Modules\Inventory\Models\StockReservation;
use Modules\Orders\Database\Factories\OrderItemFactory;
use Modules\Referrals\Models\ProductCommissionRule;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Returns\Models\Dispute;
use Modules\Returns\Models\ReturnItem;
use Modules\Reviews\Models\ProductReview;

/** Table `order_items` (docs/database/data-dictionary.md). Owned by the Orders module. */
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    protected $table = 'order_items';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'unit_discount' => 'decimal:2',
            'quantity' => 'integer',
            'line_total' => 'decimal:2',
            'returned_quantity' => 'integer',
            'commission_rate_percent' => 'decimal:2',
            'commission_base_amount' => 'decimal:2',
            'commission_unit_amount' => 'decimal:2',
            'commission_exchange_rate' => 'decimal:12',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    /** @return BelongsTo<ReferralAttribution, $this> */
    public function referralAttribution(): BelongsTo
    {
        return $this->belongsTo(ReferralAttribution::class, 'referral_attribution_id', 'id');
    }

    /** @return BelongsTo<ProductCommissionRule, $this> */
    public function commissionRule(): BelongsTo
    {
        return $this->belongsTo(ProductCommissionRule::class, 'commission_rule_id', 'id');
    }

    /** @return BelongsTo<ExchangeRate, $this> */
    public function commissionExchangeRate(): BelongsTo
    {
        return $this->belongsTo(ExchangeRate::class, 'commission_exchange_rate_id', 'id');
    }

    /** @return HasMany<StockReservation, $this> */
    public function stockReservations(): HasMany
    {
        return $this->hasMany(StockReservation::class, 'order_item_id');
    }

    /** @return HasMany<ReturnItem, $this> */
    public function returnItems(): HasMany
    {
        return $this->hasMany(ReturnItem::class, 'order_item_id');
    }

    /** @return HasMany<Dispute, $this> */
    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class, 'order_item_id');
    }

    /** @return HasMany<Commission, $this> */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'order_item_id');
    }

    /** @return HasMany<ProductReview, $this> */
    public function productReviews(): HasMany
    {
        return $this->hasMany(ProductReview::class, 'order_item_id');
    }

    protected static function newFactory(): OrderItemFactory
    {
        return OrderItemFactory::new();
    }
}
