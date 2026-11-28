<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Modules\Currency\Models\Currency;
use Modules\Orders\Models\Order;
use Modules\Payments\Http\Resources\PaymentPresenter;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Services\TransferService;

/** POST /orders/{orderId}/payment/transfer-attempts: own order only (another customer's order is 404). */
class TransferAttemptController extends Controller
{
    private const PROOF_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public function store(Request $request, string $orderId, TransferService $transfers): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $order = Order::query()->where('public_id', $orderId)->where('user_id', $user->id)->firstOrFail();
        $decimals = (int) Currency::query()->whereKey($order->currency)->value('decimal_places');

        $data = $request->validate([
            'wallet_id' => ['required', 'integer'],
            'reference_number' => ['required', 'string', 'min:3', 'max:100', 'regex:/^[A-Za-z0-9\-\/ ]+$/'],
            'proof' => ['required', 'file', 'mimes:jpeg,png,webp,pdf', 'max:5120'],
            'claimed_amount' => ['sometimes', 'nullable', 'string', 'regex:'.($decimals > 0 ? '/^\d{1,16}(\.\d{1,'.$decimals.'})?$/' : '/^\d{1,16}$/')],
        ]);

        /** @var UploadedFile $proof */
        $proof = $request->file('proof');
        // The type from the bytes, not from the name or the client's Content-Type.
        if (! in_array((new \finfo(FILEINFO_MIME_TYPE))->file($proof->getRealPath()), self::PROOF_TYPES, true)) {
            throw new ApiException('PROOF_FILE_INVALID', 422, 'files.proof_invalid');
        }
        $wallet = PaymentReceivingWallet::query()->find((int) $data['wallet_id'])
            ?? throw new ApiException('RECEIVING_WALLET_INACTIVE', 422, 'payments.receiving_wallet_inactive');

        $attempt = $transfers->submit($order, $user, $wallet, trim((string) $data['reference_number']), $proof, $data['claimed_amount'] ?? null);

        return ApiResponse::success(PaymentPresenter::attempt($attempt), status: 201);
    }
}
