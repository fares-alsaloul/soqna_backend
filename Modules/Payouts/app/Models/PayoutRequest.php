<?php

namespace Modules\Payouts\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Currency\Models\Currency;
use Modules\Currency\Models\ExchangeRate;
use Modules\Payouts\Database\Factories\PayoutRequestFactory;
use Modules\Payouts\Enums\PayoutRequestRequestType;
use Modules\Payouts\Enums\PayoutRequestStatus;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Models\ResellerWallet;
use Modules\Wallet\Models\ResellerWalletTransaction;

/** Table `payout_requests` (docs/database/data-dictionary.md). Owned by the Payouts module. */
class PayoutRequest extends Model
{
    /** @use HasFactory<PayoutRequestFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'payout_requests';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'request_type' => PayoutRequestRequestType::class,
            'status' => PayoutRequestStatus::class,
            'gross_amount' => 'decimal:2',
            'exchange_rate' => 'decimal:12',
            'converted_amount' => 'decimal:2',
            'conversion_fee' => 'decimal:2',
            'payout_fee' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'reviewed_at' => 'datetime',
            'paid_at' => 'datetime',
            'failed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ResellerProfile, $this> */
    public function resellerProfile(): BelongsTo
    {
        return $this->belongsTo(ResellerProfile::class, 'reseller_profile_id', 'id');
    }

    /** @return BelongsTo<ResellerWallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(ResellerWallet::class, 'wallet_id', 'id');
    }

    /** @return BelongsTo<ResellerPayoutAccount, $this> */
    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(ResellerPayoutAccount::class, 'payout_account_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function walletCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'wallet_currency', 'code');
    }

    /** @return BelongsTo<Currency, $this> */
    public function payoutCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'payout_currency', 'code');
    }

    /** @return BelongsTo<ExchangeRate, $this> */
    public function exchangeRate(): BelongsTo
    {
        return $this->belongsTo(ExchangeRate::class, 'exchange_rate_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by', 'id');
    }

    /** @return HasMany<PayoutRequestItem, $this> */
    public function payoutRequestItems(): HasMany
    {
        return $this->hasMany(PayoutRequestItem::class, 'payout_request_id');
    }

    /** @return HasMany<PayoutPayment, $this> */
    public function payoutPayments(): HasMany
    {
        return $this->hasMany(PayoutPayment::class, 'payout_request_id');
    }

    /** @return HasMany<ResellerWalletTransaction, $this> */
    public function resellerWalletTransactions(): HasMany
    {
        return $this->hasMany(ResellerWalletTransaction::class, 'payout_request_id');
    }

    protected static function newFactory(): PayoutRequestFactory
    {
        return PayoutRequestFactory::new();
    }
}
