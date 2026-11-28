<?php

namespace Modules\Returns\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Orders\Models\Order;
use Modules\Returns\Enums\DisputeDisputeType;
use Modules\Returns\Enums\DisputeStatus;
use Modules\Returns\Models\Dispute;

/**
 * Simple dispute log (D-57), not a ticket system: customer service opens one on an order or line after talking
 * to the customer, and it holds the commission until closed (checked in P16). Return disputes are opened and
 * closed by the return itself (D-112), never by hand here.
 */
class DisputeController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(DisputeStatus::class)],
            'type' => ['sometimes', Rule::enum(DisputeDisputeType::class)],
            'order_id' => ['sometimes', 'string', 'size:26'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = Dispute::query()->with('order:id,public_id')
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['type']), fn ($q) => $q->where('dispute_type', $data['type']))
            ->when(isset($data['order_id']), fn ($q) => $q->whereHas('order', fn ($o) => $o->where('public_id', $data['order_id'])))
            ->orderByRaw("status = 'open' desc")->orderByDesc('opened_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (Dispute $d) => $this->present($d)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'string', 'size:26'],
            'item_id' => ['sometimes', 'nullable', 'integer'],
            'type' => ['required', Rule::in(['complaint', 'refund_request', 'financial'])], // returns open their own
            'notes' => ['required', 'string', 'max:2000'],
        ]);
        $order = Order::query()->where('public_id', $data['order_id'])->firstOrFail();
        if (isset($data['item_id']) && ! DB::table('order_items')->where('order_id', $order->id)->where('id', $data['item_id'])->exists()) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['item_id' => [__('returns.item_not_in_order')]]);
        }

        $dispute = new Dispute;
        $dispute->forceFill([
            'order_id' => $order->id,
            'order_item_id' => $data['item_id'] ?? null,
            'dispute_type' => DisputeDisputeType::from((string) $data['type']),
            'status' => DisputeStatus::Open,
            'notes' => trim((string) $data['notes']),
            'opened_by' => $this->staff($request)->id,
            'opened_at' => now(),
        ])->save();
        $this->audit->record('disputes.opened', $dispute, after: ['order' => $order->public_id, 'type' => $data['type']], actor: $this->staff($request));

        return ApiResponse::success($this->present($dispute->load('order')), status: 201);
    }

    public function close(Request $request, int $disputeId): JsonResponse
    {
        $data = $request->validate(['resolution' => ['required', 'string', 'max:1000']]);

        $dispute = DB::transaction(function () use ($disputeId, $data, $request): Dispute {
            $dispute = Dispute::query()->whereKey($disputeId)->lockForUpdate()->firstOrFail();
            if ($dispute->status !== DisputeStatus::Open) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'returns.dispute_closed');
            }
            if ($dispute->dispute_type === DisputeDisputeType::Return) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'returns.dispute_follows_return'); // D-112
            }
            $dispute->forceFill([
                'status' => DisputeStatus::Closed, 'closed_by' => $this->staff($request)->id, 'closed_at' => now(),
                'resolution' => trim((string) $data['resolution']),
            ])->save();

            return $dispute;
        });
        $this->audit->record('disputes.closed', $dispute, after: ['resolution' => $dispute->resolution], actor: $this->staff($request));

        return ApiResponse::success($this->present($dispute->load('order')));
    }

    /** @return array<string, mixed> */
    private function present(Dispute $dispute): array
    {
        return [
            'id' => $dispute->id,
            'order_id' => $dispute->order?->public_id,
            'item_id' => $dispute->order_item_id,
            'type' => $dispute->dispute_type->value,
            'status' => $dispute->status->value,
            'notes' => $dispute->notes,
            'opened_by' => $dispute->opened_by,
            'opened_at' => $dispute->opened_at->toIso8601String(),
            'closed_by' => $dispute->closed_by,
            'closed_at' => $dispute->closed_at?->toIso8601String(),
            'resolution' => $dispute->resolution,
        ];
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
