<?php

namespace Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Http\Resources\OrderResource;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Resellers\Services\ResellerEligibility;

/**
 * Read-only order views (P13):
 * - the customer: own orders, from the snapshots;
 * - the marketer: lines attributed to their links, with product, quantity, a general status and the expected
 *   commission only, never who bought (D-35, D-61, BR-175).
 */
class OrderQueryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);

        $page = Order::query()
            ->where('user_id', $this->user($request)->id)
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->withCount('orderItems')
            ->orderByDesc('placed_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        $page->setCollection($page->getCollection()->map(fn (Order $o) => [
            'id' => $o->public_id,
            'status' => $o->status->value,
            'payment_method' => $o->payment_method->value,
            'grand_total' => ['amount' => (string) $o->grand_total, 'currency' => $o->currency],
            'items_count' => $o->order_items_count,
            'placed_at' => $o->placed_at->toIso8601String(),
        ]));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function show(Request $request, string $orderId): JsonResponse
    {
        $order = Order::query()->where('public_id', $orderId)->where('user_id', $this->user($request)->id)
            ->with(['orderItems.product:id,public_id', 'orderAddressSnapshots'])
            ->firstOrFail();

        return ApiResponse::success(new OrderResource($order));
    }

    /** GET /referrals/attributed-orders (reseller.active): own attributed lines, no customer data. */
    public function attributed(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['awaiting_delivery', 'delivered', 'cancelled'])],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);
        $profile = app(ResellerEligibility::class)->activeProfile($this->user($request));
        abort_if($profile === null, 403);

        $groups = [
            'awaiting_delivery' => ['pending_payment', 'confirmed', 'preparing', 'shipped'],
            'delivered' => ['delivered'],
            'cancelled' => ['cancelled', 'delivery_refused'],
        ];

        $page = OrderItem::query()
            ->select('order_items.*')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('referral_attributions as a', 'a.id', '=', 'order_items.referral_attribution_id')
            ->join('referral_links as l', 'l.id', '=', 'a.referral_link_id')
            ->where('l.reseller_profile_id', $profile->id)
            ->when(isset($data['status']), fn ($q) => $q->whereIn('orders.status', $groups[$data['status']]))
            ->with('order:id,public_id,status,currency,placed_at')
            ->orderByDesc('orders.placed_at')->orderByDesc('order_items.id')
            ->paginate((int) ($data['per_page'] ?? 20));

        $page->setCollection($page->getCollection()->map(function (OrderItem $item) use ($groups) {
            /** @var Order $order */
            $order = $item->order;
            $status = collect($groups)->search(fn (array $s) => in_array($order->status->value, $s, true)) ?: 'awaiting_delivery';
            $unit = $item->commission_unit_amount;

            return [
                'order_reference' => substr($order->public_id, -8), // enough to tell lines apart; no customer data
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'status' => $status,
                // D-61: expected, not earned. Created in P16 after payment and delivery; none when cancelled.
                'expected_commission' => $unit === null || $status === 'cancelled' ? null : [
                    'amount' => bcmul((string) $unit, (string) $item->quantity, 2),
                    'currency' => $order->currency,
                ],
                'placed_at' => $order->placed_at->toIso8601String(),
            ];
        }));

        return ApiResponse::success(JsonResource::collection($page));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
