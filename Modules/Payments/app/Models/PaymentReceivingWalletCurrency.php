<?php

namespace Modules\Payments\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Modules\Currency\Models\Currency;
use Modules\Payments\Database\Factories\PaymentReceivingWalletCurrencyFactory;

/** Table `payment_receiving_wallet_currencies` (docs/database/data-dictionary.md). Owned by the Payments module. */
class PaymentReceivingWalletCurrency extends Pivot
{
    /** @use HasFactory<PaymentReceivingWalletCurrencyFactory> */
    use HasFactory;

    protected $table = 'payment_receiving_wallet_currencies';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['wallet_id', 'currency'];

    /** @return BelongsTo<PaymentReceivingWallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(PaymentReceivingWallet::class, 'wallet_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    protected static function newFactory(): PaymentReceivingWalletCurrencyFactory
    {
        return PaymentReceivingWalletCurrencyFactory::new();
    }
}
