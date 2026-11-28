<?php

namespace Modules\Returns\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Refund;
use Modules\Returns\Database\Factories\ReturnRequestFactory;
use Modules\Returns\Enums\ReturnRequestCostBearer;
use Modules\Returns\Enums\ReturnRequestReasonType;
use Modules\Returns\Enums\ReturnRequestStatus;

/** Table `returns` (docs/database/data-dictionary.md). Owned by the Returns module. */
class ReturnRequest extends Model
{
    /** @use HasFactory<ReturnRequestFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'returns';

    protected $fillable = ['order_id', 'reason_type', 'cost_bearer', 'notes', 'decided_at', 'rejection_reason'];

    protected function casts(): array
    {
        return [
            'status' => ReturnRequestStatus::class,
            'reason_type' => ReturnRequestReasonType::class,
            'cost_bearer' => ReturnRequestCostBearer::class,
            'decided_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by', 'id');
    }

    /** @return HasMany<ReturnItem, $this> */
    public function returnItems(): HasMany
    {
        return $this->hasMany(ReturnItem::class, 'return_id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'return_id');
    }

    protected static function newFactory(): ReturnRequestFactory
    {
        return ReturnRequestFactory::new();
    }
}
