<?php

namespace Modules\Inventory\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Enums\StockMovementMovementType as Type;
use Modules\Inventory\Enums\StockReservationStatus;
use Modules\Inventory\Events\StockAdjusted;
use Modules\Inventory\Events\StockLow;
use Modules\Inventory\Events\StockOut;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\StockReservation;
use Modules\Inventory\Models\Warehouse;
use Modules\Orders\Models\OrderItem;
use stdClass;

/**
 * The only entry point for stock changes (P10). Every change runs in a transaction with
 * SELECT … FOR UPDATE on the product_stock row and writes one append-only stock_movements row
 * with the balances after it (DD-07: stored balances, movements are the reference).
 *
 * Cycle (D-64, BR-144): reserve when the order is created, release on cancel, commit
 * (shipment_deduction) when the shipment leaves, restock when a refused shipment comes back.
 *
 * Idempotency: one reservation per order item (unique order_item_id), so reserve() twice returns
 * the same reservation; release()/commit() on a reservation already in that state are no-ops;
 * receive/adjust/restock take an idempotency key (unique on stock_movements).
 */
class StockService
{
    /** Reserves the order item's quantity in one warehouse (the given one, or the first active by priority with enough stock). */
    public function reserve(OrderItem $item, ?Warehouse $warehouse = null): StockReservation
    {
        $existing = StockReservation::query()->where('order_item_id', $item->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $quantity = (int) $item->quantity;

        try {
            return DB::transaction(function () use ($item, $warehouse, $quantity): StockReservation {
                $candidates = $warehouse !== null
                    ? [$warehouse->id]
                    : Warehouse::query()->where('is_active', true)->orderBy('priority')->orderBy('id')->pluck('id')->all();

                if ($warehouse !== null && ! $warehouse->is_active) {
                    throw $this->insufficient();
                }

                // Lock every candidate row in one statement and a fixed order (no deadlock between reservations).
                $rows = DB::table('product_stock')
                    ->where('product_id', $item->product_id)
                    ->whereIn('warehouse_id', $candidates)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('warehouse_id');

                foreach ($candidates as $warehouseId) {
                    $row = $rows->get($warehouseId);
                    if ($row === null || $row->quantity_on_hand - $row->quantity_reserved < $quantity) {
                        continue;
                    }

                    $reservation = new StockReservation;
                    $reservation->forceFill([
                        'order_item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'warehouse_id' => $warehouseId,
                        'quantity' => $quantity,
                        'status' => StockReservationStatus::Active,
                    ])->save();

                    $this->apply($row, 0, $quantity, Type::Reservation, $quantity, 'order_item', $item->id);

                    return $reservation->refresh();
                }

                throw $this->insufficient();
            });
        } catch (QueryException $e) {
            // Another request reserved the same order item first (unique order_item_id): return its reservation.
            $winner = StockReservation::query()->where('order_item_id', $item->id)->first();
            if ($winner !== null) {
                return $winner;
            }
            throw $e;
        }
    }

    /** Frees an active reservation (order cancelled). Released already: no-op. Consumed: 409. */
    public function release(StockReservation $reservation): StockReservation
    {
        return DB::transaction(function () use ($reservation): StockReservation {
            $reservation = $this->lockReservation($reservation);

            return match ($reservation->status) {
                StockReservationStatus::Released => $reservation,
                StockReservationStatus::Consumed => throw new ApiException(ErrorCode::ConflictState->value, 409, 'inventory.reservation_consumed'),
                StockReservationStatus::Active => $this->finish($reservation, StockReservationStatus::Released, 0, -$reservation->quantity, Type::ReservationRelease),
            };
        });
    }

    /** Turns the reservation into a final deduction when the shipment leaves (D-64). Consumed already: no-op. Released: 409. */
    public function commit(StockReservation $reservation): StockReservation
    {
        return DB::transaction(function () use ($reservation): StockReservation {
            $reservation = $this->lockReservation($reservation);

            return match ($reservation->status) {
                StockReservationStatus::Consumed => $reservation,
                StockReservationStatus::Released => throw new ApiException(ErrorCode::ConflictState->value, 409, 'inventory.reservation_released'),
                StockReservationStatus::Active => $this->finish($reservation, StockReservationStatus::Consumed, -$reservation->quantity, -$reservation->quantity, Type::ShipmentDeduction),
            };
        });
    }

    /** Goods received into a warehouse. */
    public function receive(Product $product, Warehouse $warehouse, int $quantity, ?string $note = null, ?string $idempotencyKey = null): StockMovement
    {
        $this->assertPositive($quantity);

        return $this->idempotent($idempotencyKey, Type::StockIn, $product, $warehouse, $quantity, fn () => $this->change(
            $product, $warehouse, $quantity, 0, Type::StockIn, $quantity, null, null, $note, $idempotencyKey,
        ));
    }

    /** Manual correction with a required reason. A decrease cannot go below the reserved quantity. */
    public function adjust(Product $product, Warehouse $warehouse, int $delta, string $reason, ?string $idempotencyKey = null): StockMovement
    {
        if ($delta === 0) {
            throw $this->invalid('delta', __('inventory.delta_zero'));
        }
        if (trim($reason) === '') {
            throw $this->invalid('reason', __('inventory.reason_required'));
        }

        $type = $delta > 0 ? Type::AdjustmentIn : Type::AdjustmentOut;

        $isNew = $idempotencyKey === null || ! StockMovement::query()->where('idempotency_key', $idempotencyKey)->exists();

        $movement = $this->idempotent($idempotencyKey, $type, $product, $warehouse, abs($delta), fn () => $this->change(
            $product, $warehouse, $delta, 0, $type, abs($delta), null, null, trim($reason), $idempotencyKey,
        ));

        if ($isNew) {
            StockAdjusted::dispatch($movement);
        }

        return $movement;
    }

    /**
     * Puts goods back: a refused shipment after inspection (refused_return, D-64) or a customer return (return_restock, P15).
     */
    public function restock(Product $product, Warehouse $warehouse, int $quantity, Type $type, string $referenceType, int $referenceId, ?string $note = null, ?string $idempotencyKey = null): StockMovement
    {
        if (! in_array($type, [Type::RefusedReturn, Type::ReturnRestock], true)) {
            throw new \InvalidArgumentException('restock() takes refused_return or return_restock.');
        }
        $this->assertPositive($quantity);

        return $this->idempotent($idempotencyKey, $type, $product, $warehouse, $quantity, fn () => $this->change(
            $product, $warehouse, $quantity, 0, $type, $quantity, $referenceType, $referenceId, $note, $idempotencyKey,
        ));
    }

    /** Available to sell = on hand − reserved, over active warehouses. */
    public function available(Product $product): int
    {
        return (int) DB::table('product_stock')
            ->join('warehouses', 'warehouses.id', '=', 'product_stock.warehouse_id')
            ->where('warehouses.is_active', true)
            ->where('product_stock.product_id', $product->id)
            ->sum(DB::raw('product_stock.quantity_on_hand - product_stock.quantity_reserved'));
    }

    // ---------------------------------------------------------------------------------

    private function finish(StockReservation $reservation, StockReservationStatus $status, int $onHandDelta, int $reservedDelta, Type $type): StockReservation
    {
        $row = $this->lockRow($reservation->product_id, $reservation->warehouse_id);
        $this->apply($row, $onHandDelta, $reservedDelta, $type, $reservation->quantity, 'order_item', $reservation->order_item_id);

        $reservation->forceFill([
            'status' => $status,
            $status === StockReservationStatus::Released ? 'released_at' : 'consumed_at' => now(),
        ])->save();

        return $reservation;
    }

    private function change(Product $product, Warehouse $warehouse, int $onHandDelta, int $reservedDelta, Type $type, int $quantity, ?string $referenceType, ?int $referenceId, ?string $note, ?string $key): StockMovement
    {
        return DB::transaction(function () use ($product, $warehouse, $onHandDelta, $reservedDelta, $type, $quantity, $referenceType, $referenceId, $note, $key): StockMovement {
            $row = $this->lockRow($product->id, $warehouse->id);

            return $this->apply($row, $onHandDelta, $reservedDelta, $type, $quantity, $referenceType, $referenceId, $note, $key);
        });
    }

    /** Updates the locked balance row and writes the movement. The caller holds the lock. */
    private function apply(stdClass $row, int $onHandDelta, int $reservedDelta, Type $type, int $quantity, ?string $referenceType, ?int $referenceId, ?string $note = null, ?string $key = null): StockMovement
    {
        $onHand = (int) $row->quantity_on_hand + $onHandDelta;
        $reserved = (int) $row->quantity_reserved + $reservedDelta;

        // Same rules as the CHECK constraints, with a business error instead of a database one.
        if ($onHand < 0 || $reserved < 0 || $reserved > $onHand) {
            throw $this->insufficient();
        }

        DB::table('product_stock')
            ->where('product_id', $row->product_id)
            ->where('warehouse_id', $row->warehouse_id)
            ->update(['quantity_on_hand' => $onHand, 'quantity_reserved' => $reserved, 'updated_at' => now()]);

        $movement = new StockMovement;
        $movement->forceFill([
            'product_id' => $row->product_id,
            'warehouse_id' => $row->warehouse_id,
            'movement_type' => $type,
            'quantity' => $quantity,
            'on_hand_after' => $onHand,
            'reserved_after' => $reserved,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'idempotency_key' => $key,
            'note' => $note,
            'created_by' => Auth::id(),
        ])->save();

        // StockLow once, when available crosses the reorder level downwards (sent after commit).
        $before = (int) $row->quantity_on_hand - (int) $row->quantity_reserved;
        $after = $onHand - $reserved;
        $level = $row->reorder_level ?? null;
        if ($level !== null && $after < $before && $after <= (int) $level && $before > (int) $level) {
            StockLow::dispatch((int) $row->product_id, (int) $row->warehouse_id, $after, (int) $level);
        }
        // D-167: nothing left in this warehouse (the listener checks the other warehouses).
        if ($after <= 0 && $before > 0) {
            StockOut::dispatch((int) $row->product_id, (int) $row->warehouse_id);
        }

        $row->quantity_on_hand = $onHand;
        $row->quantity_reserved = $reserved;

        return $movement;
    }

    /** Sets or clears the reorder level of a product in a warehouse (null = no StockLow alerts). */
    public function setReorderLevel(Product $product, Warehouse $warehouse, ?int $level): void
    {
        DB::transaction(function () use ($product, $warehouse, $level): void {
            $this->lockRow($product->id, $warehouse->id);
            DB::table('product_stock')
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouse->id)
                ->update(['reorder_level' => $level, 'updated_at' => now()]);
        });
    }

    /** Creates the balance row if missing, then locks it. */
    private function lockRow(int $productId, int $warehouseId): stdClass
    {
        DB::table('product_stock')->insertOrIgnore([
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'quantity_on_hand' => 0,
            'quantity_reserved' => 0,
            'updated_at' => now(),
        ]);

        /** @var stdClass $row */
        $row = DB::table('product_stock')
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->first();

        return $row;
    }

    private function lockReservation(StockReservation $reservation): StockReservation
    {
        return StockReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Runs $operation once per key. The same key with the same operation returns the first movement;
     * with a different operation it is 409 DUPLICATE_REQUEST.
     *
     * @param  callable(): StockMovement  $operation
     */
    private function idempotent(?string $key, Type $type, Product $product, Warehouse $warehouse, int $quantity, callable $operation): StockMovement
    {
        if ($key === null) {
            return $operation();
        }

        $find = fn () => StockMovement::query()->where('idempotency_key', $key)->first();

        $existing = $find();
        if ($existing === null) {
            try {
                return $operation();
            } catch (QueryException $e) {
                $existing = $find() ?? throw $e; // a parallel request with the same key won
            }
        }

        if ($existing->movement_type !== $type || $existing->product_id !== $product->id
            || $existing->warehouse_id !== $warehouse->id || $existing->quantity !== $quantity) {
            throw ApiException::fromCode(ErrorCode::DuplicateRequest);
        }

        return $existing;
    }

    private function assertPositive(int $quantity): void
    {
        if ($quantity <= 0) {
            throw $this->invalid('quantity', __('inventory.quantity_positive'));
        }
    }

    private function insufficient(): ApiException
    {
        return new ApiException('INSUFFICIENT_STOCK', 409, 'inventory.insufficient_stock');
    }

    private function invalid(string $field, string $message): ApiException
    {
        return new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [$field => [$message]]);
    }
}
