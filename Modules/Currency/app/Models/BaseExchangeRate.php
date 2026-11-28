<?php

namespace Modules\Currency\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Currency\Database\Factories\BaseExchangeRateFactory;

/**
 * Table `base_exchange_rates` (D-163): how many YER one unit of a currency is worth, with its source and period.
 * Append-only. Every pair in exchange_rates is computed from these.
 */
class BaseExchangeRate extends Model
{
    /** @use HasFactory<BaseExchangeRateFactory> */
    use HasFactory;

    protected $table = 'base_exchange_rates';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'yer_per_unit' => 'decimal:12',
            'valid_from' => 'datetime',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /** The pairs computed from this base rate. @return HasMany<ExchangeRate, $this> */
    public function derivedRates(): HasMany
    {
        return $this->hasMany(ExchangeRate::class, 'base_exchange_rate_id');
    }

    /** Every pair this base rate took part in: computed from it, or used as the other side of a cross pair. @return Collection<int, ExchangeRate> */
    public function pairs(): Collection
    {
        return ExchangeRate::query()->with('createdBy:id,name')
            ->where(fn ($q) => $q->where('base_exchange_rate_id', $this->id)->orWhere('cross_base_exchange_rate_id', $this->id))
            ->where('valid_from', '>=', $this->valid_from)
            ->orderBy('from_currency')->orderBy('to_currency')->get();
    }

    protected static function newFactory(): BaseExchangeRateFactory
    {
        return BaseExchangeRateFactory::new();
    }
}
