<?php

namespace Modules\Payouts\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Commissions\Models\Commission;
use Modules\Payouts\Database\Factories\PayoutRequestItemFactory;
use Modules\Payouts\Enums\PayoutRequestItemStatus;

/** Table `payout_request_items` (docs/database/data-dictionary.md). Owned by the Payouts module. */
class PayoutRequestItem extends Model
{
    /** @use HasFactory<PayoutRequestItemFactory> */
    use HasFactory;

    protected $table = 'payout_request_items';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'status' => PayoutRequestItemStatus::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PayoutRequest, $this> */
    public function payoutRequest(): BelongsTo
    {
        return $this->belongsTo(PayoutRequest::class, 'payout_request_id', 'id');
    }

    /** @return BelongsTo<Commission, $this> */
    public function commission(): BelongsTo
    {
        return $this->belongsTo(Commission::class, 'commission_id', 'id');
    }

    protected static function newFactory(): PayoutRequestItemFactory
    {
        return PayoutRequestItemFactory::new();
    }
}
