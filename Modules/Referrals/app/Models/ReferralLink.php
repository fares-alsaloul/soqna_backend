<?php

namespace Modules\Referrals\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Catalog\Models\Product;
use Modules\Commissions\Models\Commission;
use Modules\Referrals\Database\Factories\ReferralLinkFactory;
use Modules\Referrals\Enums\ReferralLinkStatus;
use Modules\Resellers\Models\ResellerProfile;

/** Table `referral_links` (docs/database/data-dictionary.md). Owned by the Referrals module. */
class ReferralLink extends Model
{
    /** @use HasFactory<ReferralLinkFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'referral_links';

    protected $fillable = ['reseller_profile_id', 'product_id'];

    protected function casts(): array
    {
        return [
            'status' => ReferralLinkStatus::class,
            'disabled_at' => 'datetime',
            'clicks_count' => 'integer',
            'orders_count' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ResellerProfile, $this> */
    public function resellerProfile(): BelongsTo
    {
        return $this->belongsTo(ResellerProfile::class, 'reseller_profile_id', 'id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function disabledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disabled_by', 'id');
    }

    /** @return HasMany<ReferralClick, $this> */
    public function referralClicks(): HasMany
    {
        return $this->hasMany(ReferralClick::class, 'referral_link_id');
    }

    /** @return HasMany<ReferralAttribution, $this> */
    public function referralAttributions(): HasMany
    {
        return $this->hasMany(ReferralAttribution::class, 'referral_link_id');
    }

    /** @return HasMany<Commission, $this> */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'referral_link_id');
    }

    protected static function newFactory(): ReferralLinkFactory
    {
        return ReferralLinkFactory::new();
    }
}
