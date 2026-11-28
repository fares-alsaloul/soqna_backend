<?php

namespace Modules\Currency\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Currency\Database\Factories\ExchangeRateFactory;
use Modules\Payouts\Models\PayoutRequest;

/** Table `exchange_rates` (docs/database/data-dictionary.md). Owned by the Currency module. */
class ExchangeRate extends Model
{
    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory;

    protected $table = 'exchange_rates';

    public const UPDATED_AT = null;

    protected $fillable = ['from_currency', 'to_currency', 'rate', 'source', 'valid_from', 'expires_at'];

    /** "manual": entered by hand before D-163. "derived": computed from base rates (D-163). */
    public const ORIGIN_MANUAL = 'manual';

    public const ORIGIN_DERIVED = 'derived';

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:12',
            'valid_from' => 'datetime',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Currency, $this> */
    public function fromCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'from_currency', 'code');
    }

    /** @return BelongsTo<Currency, $this> */
    public function toCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'to_currency', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /** The base rate this pair was computed from (null for manual rows). @return BelongsTo<BaseExchangeRate, $this> */
    public function baseExchangeRate(): BelongsTo
    {
        return $this->belongsTo(BaseExchangeRate::class, 'base_exchange_rate_id');
    }

    /** For a pair between two non-YER currencies, the other base rate used. @return BelongsTo<BaseExchangeRate, $this> */
    public function crossBaseExchangeRate(): BelongsTo
    {
        return $this->belongsTo(BaseExchangeRate::class, 'cross_base_exchange_rate_id');
    }

    /** @return HasMany<PayoutRequest, $this> */
    public function payoutRequests(): HasMany
    {
        return $this->hasMany(PayoutRequest::class, 'exchange_rate_id');
    }

    protected static function newFactory(): ExchangeRateFactory
    {
        return ExchangeRateFactory::new();
    }
}
