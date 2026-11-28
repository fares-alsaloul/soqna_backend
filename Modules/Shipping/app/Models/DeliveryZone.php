<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Orders\Models\Order;
use Modules\Shipping\Database\Factories\DeliveryZoneFactory;
use Modules\Users\Models\Address;

/** Table `delivery_zones` (docs/database/data-dictionary.md). Owned by the Shipping module. */
class DeliveryZone extends Model
{
    /** @use HasFactory<DeliveryZoneFactory> */
    use HasFactory;

    protected $table = 'delivery_zones';

    protected $fillable = ['city', 'area', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return HasMany<DeliveryZoneFee, $this> */
    public function deliveryZoneFees(): HasMany
    {
        return $this->hasMany(DeliveryZoneFee::class, 'delivery_zone_id');
    }

    /** @return HasMany<Address, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class, 'delivery_zone_id');
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'delivery_zone_id');
    }

    protected static function newFactory(): DeliveryZoneFactory
    {
        return DeliveryZoneFactory::new();
    }
}
