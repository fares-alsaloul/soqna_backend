<?php

namespace Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Cart\Http\Controllers\CartController;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Http\Requests\GuestOrderRequest;
use Modules\Orders\Http\Resources\OrderResource;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\GuestCheckoutService;
use Modules\Orders\Services\OrderPricingService;
use Modules\Referrals\Services\VisitorService;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Users\Models\Address;

/**
 * Buying without signing in (D-166): the OTP for the phone, the quote for an address typed at checkout, the order
 * from the device's guest cart (X-Cart-Token), and following an order by its number and phone.
 */
class GuestCheckoutController extends Controller
{
    public function __construct(
        private readonly GuestCheckoutService $guests,
        private readonly OrderPricingService $pricing,
        private readonly CartController $carts,
        private readonly VisitorService $visitors,
    ) {}

    /** POST /guest/checkout/request-otp {phone} */
    public function requestOtp(Request $request): JsonResponse
    {
        $phone = PhoneNumber::normalize((string) $request->input('phone'));
        $request->merge(['phone' => $phone]);
        $request->validate(['phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/']]);

        $this->guests->requestOtp((string) $phone);

        return ApiResponse::success(null, __('auth.otp_sent'));
    }

    /** POST /guest/checkout/quote {delivery_zone_id}: totals for the review step, from the guest cart. */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'delivery_zone_id' => ['required', 'integer', Rule::exists('delivery_zones', 'id')->where('is_active', true)],
        ]);
        $cart = $this->carts->cart($request);
        $this->carts->useCurrency($request, $cart);

        $address = new Address;
        $address->forceFill(['delivery_zone_id' => (int) $data['delivery_zone_id']]);
        $address->setRelation('deliveryZone', DeliveryZone::query()->findOrFail((int) $data['delivery_zone_id']));

        return ApiResponse::success($this->carts->presentQuote($this->pricing->quote($cart, $address)));
    }

    /** POST /guest/orders: needs the Idempotency-Key header, like POST /orders. */
    public function store(GuestOrderRequest $request): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 16 || strlen($key) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'Idempotency-Key' => [__('orders.idempotency_key_required')],
            ]);
        }

        $data = $request->validated();
        $visitorToken = isset($data['visitor_token']) && $data['visitor_token'] !== '' ? (string) $data['visitor_token'] : null;
        $createAccount = (bool) $data['create_account'];

        $result = $this->guests->place(
            [
                'name' => trim((string) $data['name']),
                'phone' => (string) $data['phone'],
                'otp' => (string) $data['otp'],
                'delivery_zone_id' => (int) $data['delivery_zone_id'],
                'address_line' => trim((string) $data['address_line']),
                'landmark' => isset($data['landmark']) ? trim((string) $data['landmark']) : null,
                'create_account' => $createAccount,
                'password' => $createAccount ? (string) $data['password'] : null,
            ],
            $this->carts->cart($request),
            OrderPaymentMethod::from((string) $data['payment_method']),
            strtoupper((string) $data['currency']),
            $key,
            isset($data['expected_grand_total']['amount']) ? (string) $data['expected_grand_total']['amount'] : null,
            $this->visitors->find($visitorToken),
            mb_substr(trim((string) ($data['device_name'] ?? '')) ?: 'guest-checkout', 0, 100),
            $visitorToken,
        );

        $order = $result['order']->load(['orderItems.product:id,public_id', 'orderAddressSnapshots']);

        return ApiResponse::success([
            'order' => (new OrderResource($order))->resolve($request),
            // created | upgraded | existing | guest. A token only on the first answer, not on a retry.
            'account' => $result['account'],
            'token' => $result['token'],
            'token_type' => $result['token'] === null ? null : 'Bearer',
        ], status: $result['created'] ? 201 : 200);
    }

    /**
     * GET /orders/track?number=&phone=: anyone with the order number (its last 8 characters) and the buyer's phone
     * sees the status and the lines; never the address.
     */
    public function track(Request $request): JsonResponse
    {
        $request->merge(['phone' => PhoneNumber::normalize((string) $request->query('phone'))]);
        $data = $request->validate([
            'number' => ['required', 'string', 'regex:/^[0-9A-Za-z]{8}$|^[0-9A-Za-z]{26}$/'],
            'phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
        ]);
        $number = strtoupper((string) $data['number']);

        $order = Order::query()
            ->where('public_id', 'like', '%'.$number)
            ->where(fn ($q) => $q
                ->whereHas('user', fn ($u) => $u->where('phone', $data['phone']))
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('order_address_snapshots as s')
                    ->whereColumn('s.order_id', 'orders.id')->where('s.phone', $data['phone'])))
            ->with(['orderItems.product:id,public_id'])
            ->latest('placed_at')
            ->first();
        if ($order === null) {
            throw new ApiException('ORDER_NOT_FOUND', 404, 'orders.track_not_found');
        }

        $view = (new OrderResource($order))->resolve($request);
        unset($view['delivery_address'], $view['can_cancel']);
        $view['items'] = array_map(fn (array $i) => array_diff_key($i, ['id' => 1, 'sku' => 1]), $view['items']);

        return ApiResponse::success($view);
    }
}
