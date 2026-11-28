<?php

namespace Modules\Payouts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Currency\Models\Currency;
use Modules\Payouts\Database\Factories\PayoutFeeRuleFactory;
use Modules\Payouts\Enums\PayoutFeeRuleFeeType;
use Modules\Payouts\Enums\PayoutFeeRuleMethodType;

/** Table `payout_fee_rules` (docs/database/data-dictionary.md). Owned by the Payouts module. */
class PayoutFeeRule extends Model
{
    /** @use HasFactory<PayoutFeeRuleFactory> */
    use HasFactory;

    protected $table = 'payout_fee_rules';

    public const UPDATED_AT = null;

    protected $fillable = ['method_type', 'currency', 'fee_type', 'fee_value', 'min_amount', 'starts_at'];

    protected function casts(): array
    {
        return [
            'method_type' => PayoutFeeRuleMethodType::class,
            'fee_type' => PayoutFeeRuleFeeType::class,
            'fee_value' => 'decimal:4',
            'min_amount' => 'decimal:2',
            'starts_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    protected static function newFactory(): PayoutFeeRuleFactory
    {
        return PayoutFeeRuleFactory::new();
    }
}
