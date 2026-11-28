<?php

namespace Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Http\Resources\OrderResource;
use Modules\Orders\Services\CheckoutService;
use Modules\Referrals\Services\VisitorService;
use Modules\Users\Models\Address;

/**
 * POST /orders: place the order from the cart. Needs the Idempotency-Key header. Prices, totals and attribution are
 * the server's; a price, total or reseller_id in the request is ignored (BR-052, BR-130).
 */
class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly VisitorService $visitors,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 16 || strlen($key) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'Idempotency-Key' => [__('orders.idempotency_key_required')],
            ]);
        }

        $data = $request->validate([
            'address_id' => ['required', 'integer'],
            'payment_method' => ['required', Rule::enum(OrderPaymentMethod::class)],
            'currency' => ['required', 'string', 'size:3'],
            'expected_grand_total' => ['sometimes', 'nullable', 'array:amount,currency'],
            'expected_grand_total.amount' => ['required_with:expected_grand_total', 'string', 'max:20'],
            'visitor_token' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $address = Address::query()->where('user_id', $user->id)->where('is_active', true)->with('deliveryZone')->findOrFail($data['address_id']);

        $result = $this->checkout->place(
            $user,
            $address,
            OrderPaymentMethod::from((string) $data['payment_method']),
            strtoupper((string) $data['currency']),
            $key,
            isset($data['expected_grand_total']['amount']) ? (string) $data['expected_grand_total']['amount'] : null,
            $this->visitors->find($data['visitor_token'] ?? null),
        );

        $order = $result['order']->load(['orderItems.product:id,public_id', 'orderAddressSnapshots']);

        return ApiResponse::success(new OrderResource($order), status: $result['created'] ? 201 : 200);
    }
}
