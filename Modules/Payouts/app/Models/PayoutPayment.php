<?php

namespace Modules\Payouts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Currency\Models\Currency;
use Modules\Files\Models\PrivateFile;
use Modules\Payouts\Database\Factories\PayoutPaymentFactory;

/** Table `payout_payments` (docs/database/data-dictionary.md). Owned by the Payouts module. */
class PayoutPayment extends Model
{
    /** @use HasFactory<PayoutPaymentFactory> */
    use HasFactory;

    protected $table = 'payout_payments';

    public const UPDATED_AT = null;

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'paid_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PayoutRequest, $this> */
    public function payoutRequest(): BelongsTo
    {
        return $this->belongsTo(PayoutRequest::class, 'payout_request_id', 'id');
    }

    /** @return BelongsTo<PrivateFile, $this> */
    public function proofFile(): BelongsTo
    {
        return $this->belongsTo(PrivateFile::class, 'proof_file_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by', 'id');
    }

    protected static function newFactory(): PayoutPaymentFactory
    {
        return PayoutPaymentFactory::new();
    }
}
