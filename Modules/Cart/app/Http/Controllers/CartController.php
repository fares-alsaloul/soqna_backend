<?php

namespace Modules\Cart\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cart\Models\Cart;
use Modules\Cart\Services\CartService;
use Modules\Catalog\Http\Resources\ProductSummaryResource;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Models\Product;
use Modules\Currency\Models\Currency;
use Modules\Orders\Services\OrderPricingService;
use Modules\Users\Models\Address;

/**
 * The cart and the checkout quote (P13). The same actions serve a signed-in user (/cart) and a guest device
 * (/guest/cart with the X-Cart-Token header, D-166). Prices and totals are always the server's; any price, total or
 * marketer field in a request is ignored.
 */
class CartController extends Controller
{
    public function __construct(
        private readonly CartService $carts,
        private readonly OrderPricingService $pricing,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->present($request, $this->cart($request, create: false)));
    }

    /** POST /cart/merge {cart_token}: after sign-in, the device's guest cart joins the user's cart (D-166). */
    public function merge(Request $request): JsonResponse
    {
        $data = $request->validate(['cart_token' => ['sometimes', 'nullable', 'string', 'max:128']]);

        return ApiResponse::success($this->present($request, $this->carts->mergeGuestInto($this->user($request), $data['cart_token'] ?? null)));
    }

    /** PATCH /cart {currency}: the whole cart switches currency (D-28). */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['currency' => ['required', 'string', 'size:3']]);
        $cart = $this->carts->changeCurrency($this->cart($request), strtoupper((string) $data['currency']));

        return ApiResponse::success($this->present($request, $cart));
    }

    public function setItem(Request $request, string $productId): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'integer']]);
        $product = Product::query()->where('public_id', $productId)->firstOrFail();

        $cart = $this->carts->setQuantity($this->cart($request), $product, (int) $data['quantity']);

        return ApiResponse::success($this->present($request, $cart));
    }

    public function removeItem(Request $request, string $productId): JsonResponse
    {
        $product = Product::query()->where('public_id', $productId)->firstOrFail();

        return ApiResponse::success($this->present($request, $this->carts->remove($this->cart($request), $product)));
    }

    /** POST /checkout/quote {address_id}: read-only totals for the review screen. */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate(['address_id' => ['required', 'integer']]);
        $user = $this->user($request);
        $address = Address::query()->where('user_id', $user->id)->where('is_active', true)->with('deliveryZone')->findOrFail($data['address_id']);
        $cart = $this->carts->cartFor($user);
        $this->useCurrency($request, $cart);

        return ApiResponse::success($this->presentQuote($this->pricing->quote($cart, $address)));
    }

    /**
     * @param  array<string, mixed>  $quote
     * @return array<string, mixed>
     */
    public function presentQuote(array $quote): array
    {
        $money = fn (string $amount) => ['amount' => $amount, 'currency' => $quote['currency']];

        return [
            'items_subtotal' => $money($quote['items_subtotal']),
            'discount_amount' => $money($quote['discount_amount']),
            'delivery_fee' => $money($quote['delivery_fee']),
            'grand_total' => $money($quote['grand_total']),
            'payment_methods' => $quote['payment_methods'],
            'items' => array_map(fn (array $line) => [
                'product_id' => $line['product']?->public_id,
                'quantity' => $line['item']->quantity,
                'unit_price' => $money((string) $line['unit_price']),
                'line_total' => $money((string) $line['line_total']),
            ], $quote['lines']),
        ];
    }

    /** @return array<string, mixed> */
    public function present(Request $request, Cart $cart): array
    {
        $this->useCurrency($request, $cart);
        $lines = $this->pricing->lines($cart);
        $decimals = $this->pricing->decimals($cart->currency);

        $subtotal = '0';
        foreach ($lines as $line) {
            if ($line['problem'] === null) {
                $subtotal = bcadd($subtotal, (string) $line['line_total'], $decimals);
            }
        }
        $money = fn (?string $amount) => $amount === null ? null : ['amount' => $amount, 'currency' => $cart->currency];

        return [
            'currency' => $cart->currency,
            'items' => array_map(fn (array $line) => [
                'product' => $line['product'] === null ? null : (new ProductSummaryResource($line['product']))->resolve($request),
                'quantity' => $line['item']->quantity,
                'unit_price' => $money($line['unit_price']),
                'line_total' => $money($line['line_total']),
                // product_not_available | price_not_available | insufficient_stock
                'problem' => $line['problem'],
            ], $lines),
            'items_subtotal' => $money(bcadd($subtotal, '0', $decimals)),
            'items_count' => array_sum(array_map(fn (array $l) => $l['item']->quantity, $lines)),
            'can_checkout' => $lines !== [] && collect($lines)->every(fn (array $l) => $l['problem'] === null),
        ];
    }

    /** The guest cart of the X-Cart-Token header on the guest routes (D-166), otherwise the signed-in user's cart. */
    public function cart(Request $request, bool $create = true): Cart
    {
        if (str_contains((string) $request->route()?->getName(), '.guest.')) {
            return $this->carts->guestCart($request->header('X-Cart-Token'), $create);
        }

        return $this->carts->cartFor($this->user($request));
    }

    public function useCurrency(Request $request, Cart $cart): void
    {
        $request->attributes->set(PublicPresenter::CURRENCY_ATTRIBUTE, Currency::query()->findOrFail($cart->currency));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
