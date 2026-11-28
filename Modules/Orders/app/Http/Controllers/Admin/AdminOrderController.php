<?php

namespace Modules\Orders\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Payments\Http\Resources\PaymentPresenter;
use Modules\Payments\Models\Payment;
use Modules\Shipping\Http\Controllers\Admin\ShipmentController;
use Modules\Shipping\Models\Shipment;

/** Orders in the admin panel (orders.view), including the marketer each line is attributed to. */
class AdminOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'payment_method' => ['sometimes', Rule::enum(OrderPaymentMethod::class)],
            'currency' => ['sometimes', 'string', 'size:3'],
            'reseller_id' => ['sometimes', 'string', 'size:26'],
            'customer_id' => ['sometimes', 'string', 'size:26'],
            'q' => ['sometimes', 'string', 'max:26'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = Order::query()
            ->with('user:id,public_id,name,phone')
            ->withCount('orderItems')
            ->when(isset($f['status']), fn ($q) => $q->where('status', $f['status']))
            ->when(isset($f['payment_method']), fn ($q) => $q->where('payment_method', $f['payment_method']))
            ->when(isset($f['currency']), fn ($q) => $q->where('currency', strtoupper((string) $f['currency'])))
            ->when(isset($f['customer_id']), fn ($q) => $q->whereHas('user', fn ($u) => $u->where('public_id', $f['customer_id'])))
            ->when(isset($f['q']), fn ($q) => $q->where('public_id', 'like', '%'.addcslashes(strtoupper((string) $f['q']), '%_\\')))
            ->when(isset($f['from']), fn ($q) => $q->where('placed_at', '>=', $f['from']))
            ->when(isset($f['to']), fn ($q) => $q->where('placed_at', '<=', $f['to']))
            ->when(isset($f['reseller_id']), fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')
                ->from('order_items as i')
                ->join('referral_attributions as a', 'a.id', '=', 'i.referral_attribution_id')
                ->join('referral_links as l', 'l.id', '=', 'a.referral_link_id')
                ->join('reseller_profiles as p', 'p.id', '=', 'l.reseller_profile_id')
                ->join('users as u', 'u.id', '=', 'p.user_id')
                ->whereColumn('i.order_id', 'orders.id')
                ->where('u.public_id', $f['reseller_id'])))
            ->orderByDesc('placed_at')->orderByDesc('id')
            ->paginate((int) ($f['per_page'] ?? 20));

        $page->setCollection($page->getCollection()->map(fn (Order $o) => [
            'id' => $o->public_id,
            'status' => $o->status->value,
            'payment_method' => $o->payment_method->value,
            'customer' => ['id' => $o->user?->public_id, 'name' => $o->user?->name, 'phone' => $o->user?->phone],
            'grand_total' => ['amount' => (string) $o->grand_total, 'currency' => $o->currency],
            'items_count' => $o->order_items_count,
            'placed_at' => $o->placed_at->toIso8601String(),
        ]));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function show(string $orderId): JsonResponse
    {
        $order = Order::query()->where('public_id', $orderId)
            ->with(['user:id,public_id,name,phone', 'orderItems.product:id,public_id', 'orderAddressSnapshots', 'deliveryZone'])
            ->firstOrFail();

        // Marketer per attributed line, in one query.
        $marketers = DB::table('order_items as i')
            ->join('referral_attributions as a', 'a.id', '=', 'i.referral_attribution_id')
            ->join('referral_links as l', 'l.id', '=', 'a.referral_link_id')
            ->join('reseller_profiles as p', 'p.id', '=', 'l.reseller_profile_id')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('i.order_id', $order->id)
            ->get(['i.id as item_id', 'u.public_id', 'u.name', 'l.short_code'])
            ->keyBy('item_id');

        $money = fn (mixed $a) => $a === null ? null : ['amount' => (string) $a, 'currency' => $order->currency];
        $address = $order->orderAddressSnapshots->first();

        return ApiResponse::success([
            'id' => $order->public_id,
            'status' => $order->status->value,
            'payment_method' => $order->payment_method->value,
            'currency' => $order->currency,
            'locale' => $order->locale,
            'customer' => ['id' => $order->user?->public_id, 'name' => $order->user?->name, 'phone' => $order->user?->phone],
            'items' => $order->orderItems->sortBy('id')->map(function (OrderItem $i) use ($marketers, $money) {
                $m = $marketers->get($i->id);

                return [
                    'item_id' => $i->id, // referenced by shipment returns and return requests (P15)
                    'product_id' => $i->product?->public_id,
                    'sku' => $i->sku,
                    'returned_quantity' => $i->returned_quantity,
                    'name' => $i->product_name,
                    'unit_price' => $money($i->unit_price),
                    'quantity' => $i->quantity,
                    'line_total' => $money($i->line_total),
                    'referral' => $m === null ? null : [
                        'reseller' => ['id' => $m->public_id, 'name' => $m->name],
                        'link_code' => $m->short_code,
                        'commission' => $i->commission_type === null ? null : [
                            'type' => $i->commission_type,
                            'rate_percent' => $i->commission_rate_percent,
                            'unit_amount' => $money($i->commission_unit_amount),
                            'source' => $i->commission_amount_source,
                            'exchange_rate' => $i->commission_exchange_rate,
                            'rule_id' => $i->commission_rule_id,
                        ],
                    ],
                ];
            })->values()->all(),
            'items_subtotal' => $money($order->items_subtotal),
            'discount_amount' => $money($order->discount_amount),
            'delivery_fee' => $money($order->delivery_fee),
            'grand_total' => $money($order->grand_total),
            'delivery_zone' => $order->deliveryZone === null ? null : ['id' => $order->deliveryZone->id, 'city' => $order->deliveryZone->city, 'area' => $order->deliveryZone->area],
            'delivery_address' => $address === null ? null : $address->only(['recipient_name', 'phone', 'city', 'area', 'address_line', 'landmark', 'latitude', 'longitude']),
            'payment' => ($payment = Payment::query()->with('collectedBy:id,public_id,name')->where('order_id', $order->id)->first()) === null
                ? null : PaymentPresenter::present($payment, forStaff: true),
            'shipment' => ($shipment = Shipment::query()->with('order')->where('order_id', $order->id)->first()) === null
                ? null : ShipmentController::present($shipment, withEvents: true),
            'customer_confirmed_at' => $order->customer_confirmed_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $order->cancellation_reason,
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'return_window_ends_at' => $order->return_window_ends_at?->toIso8601String(),
            'return_window_closed_at' => $order->return_window_closed_at?->toIso8601String(),
            'history' => DB::table('order_status_history')->where('order_id', $order->id)->orderBy('id')
                ->get(['from_status', 'to_status', 'actor_id', 'reason', 'created_at'])
                // The raw column has no zone; send ISO 8601 like every other timestamp (stored in UTC).
                ->map(fn (object $h): array => array_merge((array) $h, [
                    'created_at' => $h->created_at === null ? null : Carbon::parse($h->created_at, 'UTC')->toIso8601String(),
                ]))->all(),
            'placed_at' => $order->placed_at->toIso8601String(),
        ]);
    }
}
