<?php

namespace Modules\Returns\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Returns\Database\Factories\DisputeFactory;
use Modules\Returns\Enums\DisputeDisputeType;
use Modules\Returns\Enums\DisputeStatus;

/** Table `disputes` (docs/database/data-dictionary.md). Owned by the Returns module. */
class Dispute extends Model
{
    /** @use HasFactory<DisputeFactory> */
    use HasFactory;

    protected $table = 'disputes';

    public $timestamps = false;

    protected $fillable = ['order_id', 'order_item_id', 'dispute_type', 'notes', 'opened_at', 'closed_at', 'resolution'];

    protected function casts(): array
    {
        return [
            'dispute_type' => DisputeDisputeType::class,
            'status' => DisputeStatus::class,
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by', 'id');
    }

    protected static function newFactory(): DisputeFactory
    {
        return DisputeFactory::new();
    }
}
