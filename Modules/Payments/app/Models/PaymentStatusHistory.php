<?php

namespace Modules\Payments\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Payments\Database\Factories\PaymentStatusHistoryFactory;

/** Table `payment_status_history` (docs/database/data-dictionary.md). Owned by the Payments module. */
class PaymentStatusHistory extends Model
{
    /** @use HasFactory<PaymentStatusHistoryFactory> */
    use HasFactory;

    protected $table = 'payment_status_history';

    public const UPDATED_AT = null;

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id', 'id');
    }

    /** @return BelongsTo<PaymentTransferAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PaymentTransferAttempt::class, 'attempt_id', 'id');
    }

    protected static function newFactory(): PaymentStatusHistoryFactory
    {
        return PaymentStatusHistoryFactory::new();
    }
}
