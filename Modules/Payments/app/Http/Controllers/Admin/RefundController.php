<?php

namespace Modules\Payments\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Currency\Models\Currency;
use Modules\Orders\Models\Order;
use Modules\Payments\Enums\RefundMethod;
use Modules\Payments\Enums\RefundStatus;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Modules\Payments\Services\RefundService;

/** Refunds in the admin panel (refunds.manage: finance). Always paid by hand; no gateway (D-87). */
class RefundController extends Controller
{
    private const PROOF_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public function __construct(private readonly RefundService $refunds) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(RefundStatus::class)],
            'order_id' => ['sometimes', 'string', 'size:26'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = Refund::query()->with('payment.order:id,public_id', 'returnRequest:id,public_id')
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['order_id']), fn ($q) => $q->whereHas('payment.order', fn ($o) => $o->where('public_id', $data['order_id'])))
            // pending first, oldest first (a queue)
            ->orderByRaw("status = 'pending' desc")->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (Refund $r) => $this->present($r)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** A refund by decision (D-30), e.g. a goodwill settlement. */
    public function store(Request $request): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 16 || strlen($key) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['Idempotency-Key' => [__('orders.idempotency_key_required')]]);
        }
        $data = $request->validate([
            'order_id' => ['required', 'string', 'size:26'],
            'amount' => ['required', 'string'],
            'method' => ['sometimes', Rule::enum(RefundMethod::class)],
            'notes' => ['required', 'string', 'max:500'],
        ]);
        $order = Order::query()->where('public_id', $data['order_id'])->firstOrFail();
        $decimals = (int) Currency::query()->whereKey($order->currency)->value('decimal_places');
        if (preg_match($decimals > 0 ? '/^\d{1,16}(\.\d{1,'.$decimals.'})?$/' : '/^\d{1,16}$/', (string) $data['amount']) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['amount' => [__('validation.regex', ['attribute' => 'amount'])]]);
        }
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();

        $refund = $this->refunds->record($payment, (string) $data['amount'], isset($data['method']) ? RefundMethod::from((string) $data['method']) : null,
            trim((string) $data['notes']), $key, $this->staff($request));

        return ApiResponse::success($this->present($refund->load('payment.order', 'returnRequest')), status: 201);
    }

    public function complete(Request $request, string $refundId): JsonResponse
    {
        $data = $request->validate([
            'reference_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'proof' => ['sometimes', 'file', 'mimes:jpeg,png,webp,pdf', 'max:5120'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $proof = $request->file('proof');
        if ($proof instanceof UploadedFile && ! in_array((new \finfo(FILEINFO_MIME_TYPE))->file($proof->getRealPath()), self::PROOF_TYPES, true)) {
            throw new ApiException('PROOF_FILE_INVALID', 422, 'files.proof_invalid');
        }

        $refund = Refund::query()->where('public_id', $refundId)->firstOrFail();
        $refund = $this->refunds->complete($refund, isset($data['reference_number']) ? trim((string) $data['reference_number']) : null,
            $proof instanceof UploadedFile ? $proof : null, $data['notes'] ?? null, $this->staff($request));

        return ApiResponse::success($this->present($refund->load('payment.order', 'returnRequest')));
    }

    /** @return array<string, mixed> */
    private function present(Refund $refund): array
    {
        return [
            'id' => $refund->public_id,
            'order_id' => $refund->payment?->order?->public_id,
            'return_id' => $refund->returnRequest?->public_id,
            'amount' => ['amount' => (string) $refund->amount, 'currency' => $refund->currency],
            'method' => $refund->method->value,
            'status' => $refund->status->value,
            'reference_number' => $refund->reference_number,
            'has_proof' => $refund->proof_file_id !== null,
            'notes' => $refund->notes,
            'processed_by' => $refund->processed_by,
            'processed_at' => $refund->processed_at?->toIso8601String(),
            'created_at' => $refund->created_at->toIso8601String(),
        ];
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
