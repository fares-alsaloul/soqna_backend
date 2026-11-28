<?php

namespace Modules\Returns\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Orders\Models\OrderItem;
use Modules\Returns\Database\Factories\ReturnItemFactory;

/** Table `return_items` (docs/database/data-dictionary.md). Owned by the Returns module. */
class ReturnItem extends Model
{
    /** @use HasFactory<ReturnItemFactory> */
    use HasFactory;

    protected $table = 'return_items';

    public $timestamps = false;

    protected $fillable = ['return_id', 'order_item_id', 'quantity', 'condition_note'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    /** @return BelongsTo<ReturnRequest, $this> */
    public function returnRequest(): BelongsTo
    {
        return $this->belongsTo(ReturnRequest::class, 'return_id', 'id');
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id', 'id');
    }

    protected static function newFactory(): ReturnItemFactory
    {
        return ReturnItemFactory::new();
    }
}
