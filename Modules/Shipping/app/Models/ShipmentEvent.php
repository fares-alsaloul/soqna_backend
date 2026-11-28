<?php

namespace Modules\Shipping\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Shipping\Database\Factories\ShipmentEventFactory;

/** Table `shipment_events` (docs/database/data-dictionary.md). Owned by the Shipping module. */
class ShipmentEvent extends Model
{
    /** @use HasFactory<ShipmentEventFactory> */
    use HasFactory;

    protected $table = 'shipment_events';

    public const UPDATED_AT = null;

    protected $fillable = ['shipment_id', 'event_type', 'note', 'occurred_at'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    protected static function newFactory(): ShipmentEventFactory
    {
        return ShipmentEventFactory::new();
    }
}
