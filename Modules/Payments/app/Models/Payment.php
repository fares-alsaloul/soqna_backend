<?php

namespace Modules\Payments\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Currency\Models\Currency;
use Modules\Orders\Models\Order;
use Modules\Payments\Database\Factories\PaymentFactory;
use Modules\Payments\Enums\PaymentMethod;
use Modules\Payments\Enums\PaymentStatus;

/** Table `payments` (docs/database/data-dictionary.md). Owned by the Payments module. */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'payments';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'amount' => 'decimal:2',
            'collected_amount' => 'decimal:2',
            'collected_at' => 'datetime',
            'paid_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by', 'id');
    }

    /** @return HasMany<PaymentTransferAttempt, $this> */
    public function paymentTransferAttempts(): HasMany
    {
        return $this->hasMany(PaymentTransferAttempt::class, 'payment_id');
    }

    /** @return HasMany<PaymentStatusHistory, $this> */
    public function paymentStatusHistories(): HasMany
    {
        return $this->hasMany(PaymentStatusHistory::class, 'payment_id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'payment_id');
    }

    protected static function newFactory(): PaymentFactory
    {
        return PaymentFactory::new();
    }
}
