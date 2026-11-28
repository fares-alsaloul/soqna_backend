<?php

namespace Modules\Orders\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Orders\Database\Factories\OrderAddressSnapshotFactory;

/** Table `order_address_snapshots` (docs/database/data-dictionary.md). Owned by the Orders module. */
class OrderAddressSnapshot extends Model
{
    /** @use HasFactory<OrderAddressSnapshotFactory> */
    use HasFactory;

    protected $table = 'order_address_snapshots';

    protected $primaryKey = 'order_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public const UPDATED_AT = null;

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    protected static function newFactory(): OrderAddressSnapshotFactory
    {
        return OrderAddressSnapshotFactory::new();
    }
}
