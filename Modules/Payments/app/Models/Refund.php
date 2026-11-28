<?php

namespace Modules\Payments\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Currency\Models\Currency;
use Modules\Files\Models\PrivateFile;
use Modules\Payments\Database\Factories\RefundFactory;
use Modules\Payments\Enums\RefundMethod;
use Modules\Payments\Enums\RefundStatus;
use Modules\Returns\Models\ReturnRequest;

/** Table `refunds` (docs/database/data-dictionary.md). Owned by the Payments module. */
class Refund extends Model
{
    /** @use HasFactory<RefundFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'refunds';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'method' => RefundMethod::class,
            'status' => RefundStatus::class,
            'processed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'id');
    }

    /** @return BelongsTo<ReturnRequest, $this> */
    public function returnRequest(): BelongsTo
    {
        return $this->belongsTo(ReturnRequest::class, 'return_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<PrivateFile, $this> */
    public function proofFile(): BelongsTo
    {
        return $this->belongsTo(PrivateFile::class, 'proof_file_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by', 'id');
    }

    protected static function newFactory(): RefundFactory
    {
        return RefundFactory::new();
    }
}
