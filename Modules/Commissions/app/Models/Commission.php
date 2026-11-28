<?php

namespace Modules\Commissions\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Commissions\Database\Factories\CommissionFactory;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Currency\Models\Currency;
use Modules\Orders\Models\OrderItem;
use Modules\Payouts\Models\PayoutRequestItem;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Referrals\Models\ReferralLink;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Models\ResellerWalletTransaction;

/** Table `commissions` (docs/database/data-dictionary.md). Owned by the Commissions module. */
class Commission extends Model
{
    /** @use HasFactory<CommissionFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'commissions';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_amount' => 'decimal:2',
            'gross_amount' => 'decimal:2',
            'returned_quantity' => 'integer',
            'reversed_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'status' => CommissionStatus::class,
            'review_hold' => 'boolean',
            'pending_at' => 'datetime',
            'approved_at' => 'datetime',
            'available_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reversed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id', 'id');
    }

    /** @return BelongsTo<ResellerProfile, $this> */
    public function resellerProfile(): BelongsTo
    {
        return $this->belongsTo(ResellerProfile::class, 'reseller_profile_id', 'id');
    }

    /** @return BelongsTo<ReferralLink, $this> */
    public function referralLink(): BelongsTo
    {
        return $this->belongsTo(ReferralLink::class, 'referral_link_id', 'id');
    }

    /** @return BelongsTo<ReferralAttribution, $this> */
    public function referralAttribution(): BelongsTo
    {
        return $this->belongsTo(ReferralAttribution::class, 'referral_attribution_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return HasMany<CommissionStatusHistory, $this> */
    public function commissionStatusHistories(): HasMany
    {
        return $this->hasMany(CommissionStatusHistory::class, 'commission_id');
    }

    /** @return HasMany<PayoutRequestItem, $this> */
    public function payoutRequestItems(): HasMany
    {
        return $this->hasMany(PayoutRequestItem::class, 'commission_id');
    }

    /** @return HasMany<ResellerWalletTransaction, $this> */
    public function resellerWalletTransactions(): HasMany
    {
        return $this->hasMany(ResellerWalletTransaction::class, 'commission_id');
    }

    protected static function newFactory(): CommissionFactory
    {
        return CommissionFactory::new();
    }
}
