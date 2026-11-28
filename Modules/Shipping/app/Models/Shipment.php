<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Inventory\Models\Warehouse;
use Modules\Orders\Models\Order;
use Modules\Shipping\Database\Factories\ShipmentFactory;
use Modules\Shipping\Enums\ShipmentStatus;

/** Table `shipments` (docs/database/data-dictionary.md). Owned by the Shipping module. */
class Shipment extends Model
{
    /** @use HasFactory<ShipmentFactory> */
    use HasFactory;

    protected $table = 'shipments';

    protected $fillable = ['order_id', 'warehouse_id', 'tracking_number', 'shipped_at', 'delivered_at'];

    protected function casts(): array
    {
        return [
            'status' => ShipmentStatus::class,
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'id');
    }

    /** @return HasMany<ShipmentEvent, $this> */
    public function shipmentEvents(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class, 'shipment_id');
    }

    protected static function newFactory(): ShipmentFactory
    {
        return ShipmentFactory::new();
    }
}
