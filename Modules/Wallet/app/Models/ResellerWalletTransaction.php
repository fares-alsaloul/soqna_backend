<?php

namespace Modules\Wallet\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Commissions\Models\Commission;
use Modules\Currency\Models\Currency;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Wallet\Database\Factories\ResellerWalletTransactionFactory;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType;

/** Table `reseller_wallet_transactions` (docs/database/data-dictionary.md). Owned by the Wallet module. */
class ResellerWalletTransaction extends Model
{
    /** @use HasFactory<ResellerWalletTransactionFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'reseller_wallet_transactions';

    public const UPDATED_AT = null;

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'entry_type' => ResellerWalletTransactionEntryType::class,
            'amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ResellerWallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(ResellerWallet::class, 'wallet_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<Commission, $this> */
    public function commission(): BelongsTo
    {
        return $this->belongsTo(Commission::class, 'commission_id', 'id');
    }

    /** @return BelongsTo<PayoutRequest, $this> */
    public function payoutRequest(): BelongsTo
    {
        return $this->belongsTo(PayoutRequest::class, 'payout_request_id', 'id');
    }

    /** @return BelongsTo<ResellerWalletTransaction, $this> */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(ResellerWalletTransaction::class, 'reversal_of_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    protected static function newFactory(): ResellerWalletTransactionFactory
    {
        return ResellerWalletTransactionFactory::new();
    }
}
