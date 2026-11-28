<?php

namespace Modules\Shipping\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Currency\Models\Currency;
use Modules\Shipping\Database\Factories\DeliveryZoneFeeFactory;

/** Table `delivery_zone_fees` (docs/database/data-dictionary.md). Owned by the Shipping module. */
class DeliveryZoneFee extends Model
{
    /** @use HasFactory<DeliveryZoneFeeFactory> */
    use HasFactory;

    protected $table = 'delivery_zone_fees';

    public const UPDATED_AT = null;

    protected $fillable = ['delivery_zone_id', 'currency', 'amount', 'starts_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'starts_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DeliveryZone, $this> */
    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    protected static function newFactory(): DeliveryZoneFeeFactory
    {
        return DeliveryZoneFeeFactory::new();
    }
}
