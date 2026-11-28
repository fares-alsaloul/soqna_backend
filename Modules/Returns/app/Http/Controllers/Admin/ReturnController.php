<?php

namespace Modules\Returns\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Orders\Models\Order;
use Modules\Returns\Enums\ReturnRequestCostBearer;
use Modules\Returns\Enums\ReturnRequestReasonType;
use Modules\Returns\Enums\ReturnRequestStatus;
use Modules\Returns\Models\ReturnRequest;
use Modules\Returns\Services\ReturnService;

/** Returns in the admin panel (returns.manage: store admin, customer service). Customers have no return screen (D-68). */
class ReturnController extends Controller
{
    public function __construct(private readonly ReturnService $returns) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(ReturnRequestStatus::class)],
            'order_id' => ['sometimes', 'string', 'size:26'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = ReturnRequest::query()->with('order:id,public_id,currency')
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['order_id']), fn ($q) => $q->whereHas('order', fn ($o) => $o->where('public_id', $data['order_id'])))
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (ReturnRequest $r) => $this->present($r)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'string', 'size:26'],
            'reason_type' => ['required', Rule::enum(ReturnRequestReasonType::class)],
            'cost_bearer' => ['sometimes', 'nullable', Rule::enum(ReturnRequestCostBearer::class)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);
        $order = Order::query()->where('public_id', $data['order_id'])->firstOrFail();

        $quantities = [];
        foreach ($data['items'] as $item) {
            $quantities[(int) $item['item_id']] = (int) $item['quantity'];
        }
        $return = $this->returns->open($order, $quantities, ReturnRequestReasonType::from((string) $data['reason_type']),
            isset($data['cost_bearer']) ? ReturnRequestCostBearer::from((string) $data['cost_bearer']) : null,
            $data['notes'] ?? null, $this->staff($request));

        return ApiResponse::success($this->present($return->refresh()->load('order')), status: 201);
    }

    public function decide(Request $request, string $returnId): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $return = $this->returns->decide($this->find($returnId), $data['decision'] === 'approve', $data['reason'] ?? null, $this->staff($request));

        return ApiResponse::success($this->present($return->load('order')));
    }

    public function receive(Request $request, string $returnId): JsonResponse
    {
        $data = $request->validate([
            'items' => ['sometimes', 'array', 'max:100'],
            'items.*.item_id' => ['required_with:items', 'integer', 'distinct'],
            'items.*.sound_quantity' => ['required_with:items', 'integer', 'min:0'],
            'items.*.condition_note' => ['sometimes', 'nullable', 'string', 'max:400'],
        ]);

        $inspection = [];
        foreach ($data['items'] ?? [] as $item) {
            $inspection[(int) $item['item_id']] = ['sound' => (int) $item['sound_quantity'], 'note' => isset($item['condition_note']) ? (string) $item['condition_note'] : null];
        }
        $result = $this->returns->receive($this->find($returnId), $inspection, $this->staff($request));
        $return = $result['return']->load('order');

        return ApiResponse::success(array_merge($this->present($return), [
            'refund_amount' => ['amount' => $result['amount'], 'currency' => $return->order?->currency],
        ]));
    }

    private function find(string $returnId): ReturnRequest
    {
        return ReturnRequest::query()->where('public_id', $returnId)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(ReturnRequest $return): array
    {
        return [
            'id' => $return->public_id,
            'order_id' => $return->order?->public_id,
            'status' => $return->status->value,
            'reason_type' => $return->reason_type->value,
            'cost_bearer' => $return->cost_bearer->value,
            'notes' => $return->notes,
            'rejection_reason' => $return->rejection_reason,
            'items' => DB::table('return_items as ri')->join('order_items as i', 'i.id', '=', 'ri.order_item_id')
                ->where('ri.return_id', $return->id)->orderBy('ri.id')
                ->get(['ri.order_item_id', 'i.sku', 'i.product_name', 'ri.quantity', 'ri.condition_note'])
                ->map(fn ($r) => ['item_id' => (int) $r->order_item_id, 'sku' => $r->sku, 'name' => $r->product_name, 'quantity' => (int) $r->quantity, 'condition_note' => $r->condition_note])
                ->all(),
            'created_by' => $return->created_by,
            'decided_by' => $return->decided_by,
            'decided_at' => $return->decided_at?->toIso8601String(),
            'created_at' => $return->created_at->toIso8601String(),
        ];
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
