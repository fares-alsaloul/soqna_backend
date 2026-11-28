<?php

namespace Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Http\Resources\OrderResource;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Models\Payment;

/**
 * Status actions. The customer may cancel their own order before preparation starts (D-68). Staff act with
 * permissions: orders.update_status (preparing, shipped, customer confirmation) and orders.cancel.
 * Delivery refusal is here (D-53); COD collection is in Payments (P14). A marketer has no action.
 */
class OrderActionController extends Controller
{
    /** Staff may set these here; confirmed comes from payment (P14), delivered / refused from delivery (P14, P15). */
    private const STAFF_TARGETS = ['preparing', 'shipped'];

    public function __construct(private readonly OrderStateMachine $machine) {}

    /** POST /orders/{orderId}/cancel: own order, before preparing (D-68). Another customer's order is 404. */
    public function cancelOwn(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $user = $this->user($request);
        $order = Order::query()->where('public_id', $orderId)->where('user_id', $user->id)->firstOrFail();

        if (! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::PendingPayment], true)) {
            throw new ApiException('ORDER_NOT_CANCELLABLE', 409, 'orders.not_cancellable');
        }
        // D-105: not while a transfer proof is under review, nor once it is paid; staff can still cancel.
        $paymentStatus = Payment::query()->where('order_id', $order->id)->first(['id', 'status'])?->status;
        if (in_array($paymentStatus, [PaymentStatus::PendingVerification, PaymentStatus::Paid], true)) {
            throw new ApiException('ORDER_NOT_CANCELLABLE', 409, 'orders.not_cancellable');
        }

        $order = $this->machine->transition($order, OrderStatus::Cancelled, $user, $data['reason'] ?? null);

        return ApiResponse::success(new OrderResource($order->load(['orderItems.product:id,public_id', 'orderAddressSnapshots'])));
    }

    public function setStatus(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(self::STAFF_TARGETS)],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $order = $this->machine->transition($this->find($orderId), OrderStatus::from((string) $data['status']), $this->user($request), $data['reason'] ?? null, byStaff: true);

        return ApiResponse::success($this->brief($order));
    }

    public function cancel(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $order = $this->machine->transition($this->find($orderId), OrderStatus::Cancelled, $this->user($request), trim((string) $data['reason']), byStaff: true);

        return ApiResponse::success($this->brief($order));
    }

    /** D-63: records that the customer confirmed a COD order by phone, before preparing. */
    public function customerConfirmation(Request $request, string $orderId): JsonResponse
    {
        $order = $this->machine->recordCustomerConfirmation($this->find($orderId), $this->user($request));

        return ApiResponse::success($this->brief($order));
    }

    /** D-53: the customer refused the shipment. The order ends with no commission and its unpaid payment is voided. */
    public function deliveryRefused(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $order = $this->find($orderId);
        if ($order->status === OrderStatus::DeliveryRefused) {
            return ApiResponse::success($this->brief($order)); // repeated request: same result
        }

        $order = $this->machine->transition($order, OrderStatus::DeliveryRefused, $this->user($request), trim((string) $data['reason']), byStaff: true);

        return ApiResponse::success($this->brief($order));
    }

    private function find(string $orderId): Order
    {
        return Order::query()->where('public_id', $orderId)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function brief(Order $order): array
    {
        return [
            'id' => $order->public_id,
            'status' => $order->status->value,
            'customer_confirmed_at' => $order->customer_confirmed_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $order->cancellation_reason,
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
