<?php

namespace Modules\Payouts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Currency\Models\Currency;
use Modules\Payouts\Database\Factories\CurrencyConversionFeeRuleFactory;
use Modules\Payouts\Enums\CurrencyConversionFeeRuleFeeType;

/** Table `currency_conversion_fee_rules` (docs/database/data-dictionary.md). Owned by the Payouts module. */
class CurrencyConversionFeeRule extends Model
{
    /** @use HasFactory<CurrencyConversionFeeRuleFactory> */
    use HasFactory;

    protected $table = 'currency_conversion_fee_rules';

    public const UPDATED_AT = null;

    protected $fillable = ['from_currency', 'to_currency', 'fee_type', 'fee_value', 'starts_at'];

    protected function casts(): array
    {
        return [
            'fee_type' => CurrencyConversionFeeRuleFeeType::class,
            'fee_value' => 'decimal:4',
            'starts_at' => 'datetime',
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

    protected static function newFactory(): CurrencyConversionFeeRuleFactory
    {
        return CurrencyConversionFeeRuleFactory::new();
    }
}
