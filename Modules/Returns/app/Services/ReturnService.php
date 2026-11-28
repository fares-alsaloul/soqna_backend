<?php

namespace Modules\Returns\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Enums\StockMovementMovementType as MovementType;
use Modules\Inventory\Models\StockReservation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Payments\Services\RefundService;
use Modules\Returns\Enums\DisputeDisputeType;
use Modules\Returns\Enums\DisputeStatus;
use Modules\Returns\Enums\ReturnRequestCostBearer as Bearer;
use Modules\Returns\Enums\ReturnRequestReasonType as Reason;
use Modules\Returns\Enums\ReturnRequestStatus as Status;
use Modules\Returns\Events\OrderItemReturned;
use Modules\Returns\Models\ReturnRequest;

/**
 * Returns (state machine §7, D-30, D-68, D-108 to D-112).
 *
 * Customer service registers the return in the panel after the customer writes on WhatsApp (D-68), inside the
 * order's stored return window, for lines and quantities (partial returns allowed). Opening it opens a "return"
 * dispute per line, which holds the line's commission (D-112, BR-153). Receiving puts only the sound quantity back
 * in stock (D-111), records the returned quantity, and announces OrderItemReturned with the amount from the price
 * snapshot. The refund itself is created from the received return (batch 4).
 */
class ReturnService
{
    public function __construct(private readonly StockService $stock, private readonly AuditLogger $audit) {}

    /**
     * @param  array<int, int>  $quantities  order_item_id => quantity
     */
    public function open(Order $order, array $quantities, Reason $reason, ?Bearer $bearer, ?string $notes, User $staff): ReturnRequest
    {
        $return = DB::transaction(function () use ($order, $quantities, $reason, $bearer, $notes, $staff): ReturnRequest {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== OrderStatus::Delivered || $order->return_window_ends_at === null) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'returns.order_not_delivered');
            }
            if (now()->greaterThan($order->return_window_ends_at)) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'returns.window_closed');
            }

            $items = OrderItem::query()->where('order_id', $order->id)->lockForUpdate()->get()->keyBy('id');
            foreach ($quantities as $itemId => $quantity) {
                $item = $items->get($itemId) ?? $this->invalid('items', __('returns.item_not_in_order'));
                $available = $this->returnable($item);
                if ($quantity < 1 || $quantity > $available) {
                    $this->invalid('items', __('returns.quantity_range', ['sku' => $item->sku, 'max' => $available]));
                }
            }

            $return = new ReturnRequest;
            $return->forceFill([
                'order_id' => $order->id,
                'status' => Status::Requested,
                'reason_type' => $reason,
                // BR-151: the store bears defects and its own mistakes; the customer a change of mind.
                'cost_bearer' => match ($reason) {
                    Reason::Defect, Reason::WrongItem => Bearer::Store,
                    Reason::ChangeOfMind => Bearer::Customer,
                    Reason::Other => $bearer ?? $this->invalid('cost_bearer', __('returns.cost_bearer_required')),
                },
                'notes' => $notes,
                'created_by' => $staff->id,
            ])->save();

            foreach ($quantities as $itemId => $quantity) {
                DB::table('return_items')->insert(['return_id' => $return->id, 'order_item_id' => $itemId, 'quantity' => $quantity]);
                // D-112: an open return is a dispute on the line; it holds the line's commission until closed.
                DB::table('disputes')->insert([
                    'order_id' => $order->id, 'order_item_id' => $itemId, 'dispute_type' => DisputeDisputeType::Return->value,
                    'status' => DisputeStatus::Open->value, 'notes' => "return {$return->public_id}",
                    'opened_by' => $staff->id, 'opened_at' => now(),
                ]);
            }

            return $return;
        });

        $this->audit->record('returns.opened', $return, after: ['order' => $order->public_id, 'items' => $quantities, 'reason' => $reason->value], actor: $staff);

        return $return;
    }

    public function decide(ReturnRequest $return, bool $approve, ?string $reason, User $staff): ReturnRequest
    {
        $reason = $reason === null ? null : trim($reason);
        if (! $approve && ($reason === null || $reason === '')) {
            $this->invalid('reason', __('returns.rejection_reason_required'));
        }

        $return = DB::transaction(function () use ($return, $approve, $reason, $staff): ReturnRequest {
            $return = ReturnRequest::query()->whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($return->status !== Status::Requested) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'returns.not_requested');
            }
            $return->forceFill([
                'status' => $approve ? Status::Approved : Status::Rejected,
                'decided_by' => $staff->id,
                'decided_at' => now(),
                'rejection_reason' => $approve ? null : $reason,
            ])->save();
            if (! $approve) {
                $this->closeDisputes($return, $staff, "rejected: {$reason}"); // the commission continues its cycle
            }

            return $return;
        });

        $this->audit->record($approve ? 'returns.approved' : 'returns.rejected', $return, actor: $staff, meta: $approve ? [] : ['reason' => $reason]);

        return $return;
    }

    /**
     * The goods are back and inspected. D-111: only the sound quantity returns to stock; the refund still covers the
     * full returned quantity. Fires OrderItemReturned per line.
     *
     * @param  array<int, array{sound: int, note: ?string}>  $inspection  order_item_id => sound quantity and note (missing = all sound)
     * @return array{return: ReturnRequest, amount: string, lines: list<array{item: OrderItem, quantity: int, amount: string}>}
     */
    public function receive(ReturnRequest $return, array $inspection, User $staff): array
    {
        $lines = [];
        $amount = '0';

        $return = DB::transaction(function () use ($return, $inspection, $staff, &$lines, &$amount): ReturnRequest {
            $return = ReturnRequest::query()->whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($return->status !== Status::Approved) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'returns.not_approved');
            }
            /** @var Order $order */
            $order = Order::query()->whereKey($return->order_id)->lockForUpdate()->firstOrFail();
            $rows = DB::table('return_items')->where('return_id', $return->id)->orderBy('id')->get();
            foreach (array_keys($inspection) as $itemId) {
                if (! $rows->contains('order_item_id', $itemId)) {
                    $this->invalid('items', __('returns.item_not_in_return'));
                }
            }
            $warehouses = StockReservation::query()->whereIn('order_item_id', $rows->pluck('order_item_id'))->pluck('warehouse_id', 'order_item_id');

            foreach ($rows as $row) {
                $item = OrderItem::query()->whereKey($row->order_item_id)->lockForUpdate()->firstOrFail();
                $quantity = (int) $row->quantity;
                $sound = $inspection[$item->id]['sound'] ?? $quantity;
                if ($sound < 0 || $sound > $quantity) {
                    $this->invalid('items', __('returns.sound_quantity_range', ['sku' => $item->sku, 'max' => $quantity]));
                }
                if ($sound > 0) {
                    $warehouse = Warehouse::query()->findOrFail($warehouses[$item->id] ?? throw ApiException::fromCode(ErrorCode::ConflictState));
                    $this->stock->restock(Product::query()->findOrFail($item->product_id), $warehouse, $sound, MovementType::ReturnRestock,
                        'return', $return->id, null, "return:{$return->id}:{$item->id}");
                }
                $note = $inspection[$item->id]['note'] ?? null;
                if ($sound < $quantity) {
                    $note = trim(($note ?? '').' | damaged x'.($quantity - $sound), ' |');
                }
                DB::table('return_items')->where('id', $row->id)->update(['condition_note' => $note === null ? null : mb_substr($note, 0, 500)]);

                $item->forceFill(['returned_quantity' => $item->returned_quantity + $quantity])->save();
                // Amount from the price snapshot (BR-133): (unit price - unit discount) x quantity.
                $lineAmount = bcmul(bcsub((string) $item->unit_price, (string) $item->unit_discount, 2), (string) $quantity, 2);
                $amount = bcadd($amount, $lineAmount, 2);
                $lines[] = ['item' => $item, 'quantity' => $quantity, 'amount' => $lineAmount];
            }

            // D-109: a full return for the store's fault also refunds the delivery fee.
            $fullyReturned = OrderItem::query()->where('order_id', $order->id)->whereColumn('returned_quantity', '<', 'quantity')->doesntExist();
            if ($fullyReturned && $return->cost_bearer === Bearer::Store) {
                $amount = bcadd($amount, (string) $order->delivery_fee, 2);
            }

            $return->forceFill(['status' => Status::Received])->save();
            app(RefundService::class)->createForReturn($return, $amount, $staff); // completed by finance (batch 4)

            return $return;
        });

        $this->audit->record('returns.received', $return, after: ['amount' => $amount, 'inspection' => $inspection], actor: $staff);
        foreach ($lines as $line) {
            OrderItemReturned::dispatch($line['item'], $return, $line['quantity'], $line['amount']);
        }

        return ['return' => $return, 'amount' => $amount, 'lines' => $lines];
    }

    /** Quantity still returnable: bought − already returned − held by returns still requested or approved. */
    public function returnable(OrderItem $item): int
    {
        $held = (int) DB::table('return_items as ri')->join('returns as r', 'r.id', '=', 'ri.return_id')
            ->where('ri.order_item_id', $item->id)->whereIn('r.status', [Status::Requested->value, Status::Approved->value])
            ->sum('ri.quantity');

        return max(0, $item->quantity - $item->returned_quantity - $held);
    }

    /** D-112: closes the return's open disputes (rejection now, refund completion in batch 4). */
    public function closeDisputes(ReturnRequest $return, User $staff, string $resolution): void
    {
        DB::table('disputes')
            ->where('order_id', $return->order_id)->where('dispute_type', DisputeDisputeType::Return->value)
            ->where('status', DisputeStatus::Open->value)->where('notes', "return {$return->public_id}")
            ->update(['status' => DisputeStatus::Closed->value, 'closed_by' => $staff->id, 'closed_at' => now(), 'resolution' => mb_substr($resolution, 0, 1000)]);
    }

    private function invalid(string $field, string $message): never
    {
        throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [$field => [$message]]);
    }
}
