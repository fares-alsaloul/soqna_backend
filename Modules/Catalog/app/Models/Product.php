<?php

namespace Modules\Catalog\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Cart\Models\CartItem;
use Modules\Catalog\Database\Factories\ProductFactory;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\StockReservation;
use Modules\Orders\Models\OrderItem;
use Modules\Referrals\Models\ProductCommissionRule;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Referrals\Models\ReferralLink;
use Modules\Reviews\Models\ProductReview;
use Modules\SpecialRequests\Models\SpecialRequest;

/** Table `products` (docs/database/data-dictionary.md). Owned by the Catalog module. */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'products';

    protected $fillable = ['sku', 'barcode', 'slug', 'category_id', 'is_marketable'];

    protected function casts(): array
    {
        return [
            'status' => ProductStatus::class,
            'is_marketable' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /** @return HasMany<ProductTranslation, $this> */
    public function productTranslations(): HasMany
    {
        return $this->hasMany(ProductTranslation::class, 'product_id');
    }

    /** @return HasMany<ProductImage, $this> */
    public function productImages(): HasMany
    {
        return $this->hasMany(ProductImage::class, 'product_id');
    }

    /** @return HasOne<ProductImage, $this> */
    public function primaryImage(): HasOne
    {
        return $this->hasOne(ProductImage::class, 'product_id')->where('is_primary', true);
    }

    /** @return HasMany<ProductPrice, $this> */
    public function productPrices(): HasMany
    {
        return $this->hasMany(ProductPrice::class, 'product_id');
    }

    /** D-165 (also used by scopeBindings for {discount}). @return HasMany<ProductDiscount, $this> */
    public function discounts(): HasMany
    {
        return $this->hasMany(ProductDiscount::class, 'product_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'product_id');
    }

    /** @return HasMany<ProductCommissionRule, $this> */
    public function productCommissionRules(): HasMany
    {
        return $this->hasMany(ProductCommissionRule::class, 'product_id');
    }

    /** @return HasMany<ReferralLink, $this> */
    public function referralLinks(): HasMany
    {
        return $this->hasMany(ReferralLink::class, 'product_id');
    }

    /** @return HasMany<ReferralAttribution, $this> */
    public function referralAttributions(): HasMany
    {
        return $this->hasMany(ReferralAttribution::class, 'product_id');
    }

    /** @return HasMany<CartItem, $this> */
    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class, 'product_id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'product_id');
    }

    /** @return HasMany<StockReservation, $this> */
    public function stockReservations(): HasMany
    {
        return $this->hasMany(StockReservation::class, 'product_id');
    }

    /** @return HasMany<ProductReview, $this> */
    public function productReviews(): HasMany
    {
        return $this->hasMany(ProductReview::class, 'product_id');
    }

    /** @return HasMany<SpecialRequest, $this> */
    public function specialRequests(): HasMany
    {
        return $this->hasMany(SpecialRequest::class, 'product_id');
    }

    protected static function newFactory(): ProductFactory
    {
        return ProductFactory::new();
    }
}
