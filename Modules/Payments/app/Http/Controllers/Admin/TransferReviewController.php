<?php

namespace Modules\Payments\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Currency\Models\Currency;
use Modules\Files\Models\PrivateFile;
use Modules\Payments\Enums\PaymentTransferAttemptStatus as AttemptStatus;
use Modules\Payments\Http\Resources\PaymentPresenter;
use Modules\Payments\Models\PaymentTransferAttempt;
use Modules\Payments\Services\TransferService;

/**
 * Transfer review queue. payment_transfers.view: list, details, proof. payment_transfers.verify: verify, reject (D-104).
 * The proof is reached only through a short signed link, and every opening is audited (D-106).
 */
class TransferReviewController extends Controller
{
    private const PROOF_LINK_MINUTES = 5;

    public function __construct(private readonly TransferService $transfers, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(AttemptStatus::class)],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = PaymentTransferAttempt::query()
            ->with('payment.order:id,public_id,user_id,status', 'payment.order.user:id,public_id,name,phone')
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            // pending_verification first, oldest first (a queue)
            ->orderByRaw("status = 'pending_verification' desc")->orderBy('submitted_at')->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        $page->setCollection($page->getCollection()->map(fn (PaymentTransferAttempt $a) => $this->present($a)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function show(string $attemptId): JsonResponse
    {
        return ApiResponse::success($this->present($this->find($attemptId), detailed: true));
    }

    /** A signed link valid for a few minutes; the file is never on a public disk or URL. */
    public function proof(Request $request, string $attemptId): JsonResponse
    {
        $attempt = $this->find($attemptId);
        $file = PrivateFile::query()->findOrFail($attempt->proof_file_id);
        $expiresAt = now()->addMinutes(self::PROOF_LINK_MINUTES);

        $url = Storage::disk($file->disk)->temporaryUrl($file->path, $expiresAt);
        $this->audit->record('payments.transfer_proof_viewed', $attempt, actor: $this->staff($request));

        return ApiResponse::success(['url' => $url, 'mime_type' => $file->mime_type, 'expires_at' => $expiresAt->toIso8601String()]);
    }

    public function verify(Request $request, string $attemptId): JsonResponse
    {
        $attempt = $this->find($attemptId);
        $decimals = (int) Currency::query()->whereKey($attempt->currency)->value('decimal_places');
        $data = $request->validate([
            'received_amount' => ['required', 'string', 'regex:'.($decimals > 0 ? '/^\d{1,16}(\.\d{1,'.$decimals.'})?$/' : '/^\d{1,16}$/')],
        ]);

        $result = $this->transfers->verify($attempt, (string) $data['received_amount'], $this->staff($request));

        return ApiResponse::success(array_merge($this->present($result['attempt']->refresh(), detailed: true), [
            'surplus' => $result['surplus'] === null ? null : ['amount' => $result['surplus'], 'currency' => $attempt->currency],
        ]));
    }

    public function reject(Request $request, string $attemptId): JsonResponse
    {
        $data = $request->validate(['reason' => ['present', 'nullable', 'string', 'max:500']]);

        $attempt = $this->transfers->reject($this->find($attemptId), (string) ($data['reason'] ?? ''), $this->staff($request));

        return ApiResponse::success($this->present($attempt->refresh(), detailed: true));
    }

    private function find(string $attemptId): PaymentTransferAttempt
    {
        return PaymentTransferAttempt::query()->where('public_id', $attemptId)
            ->with('payment.order:id,public_id,user_id,status,grand_total,currency', 'payment.order.user:id,public_id,name,phone')
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(PaymentTransferAttempt $attempt, bool $detailed = false): array
    {
        $order = $attempt->payment?->order;
        $data = array_merge(PaymentPresenter::attempt($attempt), [
            'order' => $order === null ? null : ['id' => $order->public_id, 'status' => $order->status->value],
            'customer' => $order?->user === null ? null : ['id' => $order->user->public_id, 'name' => $order->user->name, 'phone' => $order->user->phone],
            'payment_status' => $attempt->payment?->status->value,
        ]);

        if ($detailed) {
            $data['reference_used_elsewhere'] = $this->transfers->referenceUsedElsewhere($attempt);
            $data['reviewed_by'] = $attempt->reviewed_by === null ? null : User::query()->whereKey($attempt->reviewed_by)->value('public_id');
            $data['attempt_number'] = PaymentTransferAttempt::query()->where('payment_id', $attempt->payment_id)->where('id', '<=', $attempt->id)->count();
        }

        return $data;
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
