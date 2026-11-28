<?php

namespace Modules\Payments\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Currency\Models\Currency;
use Modules\Orders\Models\Order;
use Modules\Payments\Http\Resources\PaymentPresenter;
use Modules\Payments\Services\PaymentService;

/** POST /admin/orders/{orderId}/cod-collection (payments.collect_cod): the COD "payment confirmation" (D-53, D-107). */
class CodCollectionController extends Controller
{
    public function __invoke(Request $request, string $orderId, PaymentService $payments): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 16 || strlen($key) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'Idempotency-Key' => [__('orders.idempotency_key_required')],
            ]);
        }

        $order = Order::query()->where('public_id', $orderId)->firstOrFail();
        $decimals = (int) Currency::query()->whereKey($order->currency)->value('decimal_places');
        $pattern = $decimals > 0 ? '/^\d{1,16}(\.\d{1,'.$decimals.'})?$/' : '/^\d{1,16}$/';

        $data = $request->validate([
            'amount' => ['required', 'string', 'regex:'.$pattern],
            'collected_at' => ['sometimes', 'nullable', 'date'],
        ]);
        $at = isset($data['collected_at']) ? Carbon::parse((string) $data['collected_at']) : null;
        if ($at !== null && $at->isFuture()) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'collected_at' => [__('payments.collected_at_future')],
            ]);
        }

        /** @var User $staff */
        $staff = $request->user();
        $result = $payments->recordCodCollection($order, (string) $data['amount'], $at, $staff, $key);

        return ApiResponse::success(PaymentPresenter::present($result['payment']->load('collectedBy'), forStaff: true));
    }
}
