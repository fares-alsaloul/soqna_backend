<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Orders\Models\Order;
use Modules\Payments\Http\Resources\PaymentPresenter;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Services\ReceivingWalletService;

/** Customer payment views (P14). Own orders only: another customer's order is 404. */
class PaymentController extends Controller
{
    public function __construct(private readonly ReceivingWalletService $wallets) {}

    /** GET /payment-methods?currency=: cod, and wallet_transfer only while an active wallet accepts the currency (D-87, D-102). */
    public function methods(Request $request): JsonResponse
    {
        $currency = $this->currency($request);
        $codes = ['cod'];
        if ($this->wallets->availableFor($currency)) {
            $codes[] = 'wallet_transfer';
        }

        return ApiResponse::success(array_map(fn (string $code) => ['code' => $code, 'label' => __("payments.methods.{$code}")], $codes));
    }

    /** GET /payment-receiving-wallets?currency=: active wallets accepting the currency, with the details to transfer to. */
    public function wallets(Request $request): JsonResponse
    {
        $list = $this->wallets->activeFor($this->currency($request))->get();

        return ApiResponse::success($list->map(fn (PaymentReceivingWallet $w) => [
            'id' => $w->id,
            'wallet_type' => $w->wallet_type,
            'wallet_number' => $w->wallet_number,
            'holder_name' => $w->holder_name,
            ...PaymentPresenter::walletApp($w),
        ])->values()->all());
    }

    /** GET /orders/{orderId}/payment */
    public function showForOrder(Request $request, string $orderId): JsonResponse
    {
        $order = Order::query()->where('public_id', $orderId)->where('user_id', $this->user($request)->id)->firstOrFail();
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();

        return ApiResponse::success(PaymentPresenter::present($payment));
    }

    /** The order or cart currency the app passes; else the user's preferred currency. */
    private function currency(Request $request): string
    {
        $data = $request->validate(['currency' => ['sometimes', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)]]);

        // Public route (D-166): a signed-in caller is read from the bearer token; a guest falls back to YER.
        $user = $request->user() ?? auth('sanctum')->user();

        return strtoupper((string) ($data['currency'] ?? ($user instanceof User ? $user->preferred_currency : null) ?? 'YER'));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
