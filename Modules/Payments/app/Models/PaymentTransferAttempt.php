<?php

namespace Modules\Payments\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Currency\Models\Currency;
use Modules\Files\Models\PrivateFile;
use Modules\Payments\Database\Factories\PaymentTransferAttemptFactory;
use Modules\Payments\Enums\PaymentTransferAttemptStatus;

/** Table `payment_transfer_attempts` (docs/database/data-dictionary.md). Owned by the Payments module. */
class PaymentTransferAttempt extends Model
{
    /** @use HasFactory<PaymentTransferAttemptFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'payment_transfer_attempts';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'expected_amount' => 'decimal:2',
            'claimed_amount' => 'decimal:2',
            'status' => PaymentTransferAttemptStatus::class,
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'id');
    }

    /** @return BelongsTo<PaymentReceivingWallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(PaymentReceivingWallet::class, 'wallet_id', 'id');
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
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by', 'id');
    }

    protected static function newFactory(): PaymentTransferAttemptFactory
    {
        return PaymentTransferAttemptFactory::new();
    }
}
