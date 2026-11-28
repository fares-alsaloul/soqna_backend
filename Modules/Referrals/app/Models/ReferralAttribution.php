<?php

namespace Modules\Referrals\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Catalog\Models\Product;
use Modules\Commissions\Models\Commission;
use Modules\Orders\Models\OrderItem;
use Modules\Referrals\Database\Factories\ReferralAttributionFactory;
use Modules\Referrals\Enums\ReferralAttributionStatus;

/** Table `referral_attributions` (docs/database/data-dictionary.md). Owned by the Referrals module. */
class ReferralAttribution extends Model
{
    /** @use HasFactory<ReferralAttributionFactory> */
    use HasFactory;

    protected $table = 'referral_attributions';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'status' => ReferralAttributionStatus::class,
            'attributed_at' => 'datetime',
            'expires_at' => 'datetime',
            'user_linked_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ReferralVisitor, $this> */
    public function visitor(): BelongsTo
    {
        return $this->belongsTo(ReferralVisitor::class, 'visitor_id', 'id');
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

    /** @return BelongsTo<ReferralLink, $this> */
    public function referralLink(): BelongsTo
    {
        return $this->belongsTo(ReferralLink::class, 'referral_link_id', 'id');
    }

    /** @return BelongsTo<ReferralClick, $this> */
    public function click(): BelongsTo
    {
        return $this->belongsTo(ReferralClick::class, 'click_id', 'id');
    }

    /** @return BelongsTo<ReferralAttribution, $this> */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(ReferralAttribution::class, 'replaced_by_id', 'id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'referral_attribution_id');
    }

    /** @return HasMany<Commission, $this> */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'referral_attribution_id');
    }

    protected static function newFactory(): ReferralAttributionFactory
    {
        return ReferralAttributionFactory::new();
    }
}
