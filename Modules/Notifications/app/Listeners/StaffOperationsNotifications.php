<?php

namespace Modules\Notifications\Listeners;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Events\StockLow;
use Modules\Inventory\Events\StockOut;
use Modules\Inventory\Services\StockAvailability;
use Modules\Notifications\Services\Notifier;
use Modules\Orders\Events\OrderCancelled;
use Modules\Orders\Events\OrderPlaced;
use Modules\Orders\Events\OrderStatusChanged;
use Modules\Orders\Models\Order;

/**
 * What the admin panel tells staff about day-to-day work (D-167). In-app only, to the staff holding the permission
 * of that work (system admins always): the panel's bell polls them and plays a sound for new ones.
 * - orders.update_status: a new order, an order the customer cancelled, a delivery refused.
 * - inventory.manage: a product down to its reorder level, a product with nothing left (hidden from customers).
 * Special requests and review reports are sent from their own services.
 */
class StaffOperationsNotifications
{
    public function __construct(private readonly Notifier $notifier) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(OrderPlaced::class, [self::class, 'orderPlaced']);
        $events->listen(OrderCancelled::class, [self::class, 'orderCancelled']);
        $events->listen(OrderStatusChanged::class, [self::class, 'deliveryRefused']);
        $events->listen(StockLow::class, [self::class, 'stockLow']);
        $events->listen(StockOut::class, [self::class, 'stockOut']);
    }

    public function orderPlaced(OrderPlaced $e): void
    {
        $o = $e->order;
        $this->notifier->notifyPermission('orders.update_status', 'staff_order_placed', [
            'number' => self::number($o),
            'amount' => $o->grand_total.' '.$o->currency,
            'method' => (string) $o->payment_method->value,
        ], self::orderLink($o), "staff:order:{$o->id}:placed");
    }

    /** Only when the customer cancelled; a cancellation by staff is their own action. */
    public function orderCancelled(OrderCancelled $e): void
    {
        $o = $e->order;
        if ($o->cancelled_by === null || $o->cancelled_by !== $o->user_id) {
            return;
        }
        $this->notifier->notifyPermission('orders.update_status', 'staff_order_cancelled', [
            'number' => self::number($o),
            'reason' => (string) ($e->reason ?? '—'),
        ], self::orderLink($o), "staff:order:{$o->id}:cancelled-by-customer");
    }

    public function deliveryRefused(OrderStatusChanged $e): void
    {
        if ($e->to !== 'delivery_refused') {
            return;
        }
        $o = $e->order;
        $this->notifier->notifyPermission('orders.update_status', 'staff_delivery_refused', [
            'number' => self::number($o),
        ], self::orderLink($o), "staff:order:{$o->id}:delivery-refused");
    }

    public function stockLow(StockLow $e): void
    {
        $this->notifier->notifyPermission('inventory.manage', 'staff_stock_low', [
            'product' => self::productName($e->productId),
            'available' => $e->available,
        ], self::productLink($e->productId), "staff:stock:{$e->productId}:{$e->warehouseId}:low:".now()->format('YmdHi'));
    }

    /** Sent once each time the product's total available units reach zero. */
    public function stockOut(StockOut $e): void
    {
        if (app(StockAvailability::class)->forProduct($e->productId) > 0) {
            return; // another warehouse still has some: customers still see it
        }
        $this->notifier->notifyPermission('inventory.manage', 'staff_stock_out', [
            'product' => self::productName($e->productId),
        ], self::productLink($e->productId), "staff:stock:{$e->productId}:out:".now()->format('YmdHi'));
    }

    private static function number(Order $o): string
    {
        return substr((string) $o->public_id, -8);
    }

    /** @return array<string, string> */
    private static function orderLink(Order $o): array
    {
        return ['screen' => 'admin_order', 'id' => (string) $o->public_id];
    }

    /** @return array<string, string> */
    private static function productLink(int $productId): array
    {
        return ['screen' => 'admin_product', 'id' => (string) Product::query()->whereKey($productId)->value('public_id')];
    }

    private static function productName(int $productId): string
    {
        return (string) (DB::table('product_translations')->where('product_id', $productId)->where('locale', 'ar')->value('name')
            ?? Product::query()->whereKey($productId)->value('sku') ?? '');
    }
}
