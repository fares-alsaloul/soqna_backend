<?php

namespace Modules\Inventory\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Enums\StockMovementMovementType;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;

/**
 * Stock in the admin panel: balances, movement history, receipts and adjustments, reorder levels.
 * inventory.view to read, inventory.manage to change (permissions-matrix.md). All changes go through StockService.
 */
class InventoryController extends Controller
{
    public function __construct(
        private readonly StockService $stock,
        private readonly AuditLogger $audit,
    ) {}

    /** Balances per product and warehouse. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'product_id' => ['sometimes', 'string', 'size:26'],
            'warehouse_id' => ['sometimes', 'integer'],
            'low_stock' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $query = DB::table('product_stock as s')
            ->join('products as p', 'p.id', '=', 's.product_id')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->select([
                'p.public_id as product_id', 'p.sku', 'w.id as warehouse_id', 'w.code as warehouse_code',
                's.quantity_on_hand', 's.quantity_reserved', 's.reorder_level', 's.updated_at',
            ])
            ->when(isset($filters['product_id']), fn ($q) => $q->where('p.public_id', $filters['product_id']))
            ->when(isset($filters['warehouse_id']), fn ($q) => $q->where('s.warehouse_id', $filters['warehouse_id']))
            ->when($request->boolean('low_stock'), fn ($q) => $q->whereNotNull('s.reorder_level')
                ->whereRaw('s.quantity_on_hand - s.quantity_reserved <= s.reorder_level'))
            ->orderBy('p.sku')->orderBy('w.priority');

        $page = $query->paginate((int) ($filters['per_page'] ?? 50));
        $page->setCollection($page->getCollection()->map(fn (\stdClass $r) => [
            'product_id' => $r->product_id,
            'sku' => $r->sku,
            'warehouse_id' => (int) $r->warehouse_id,
            'warehouse_code' => $r->warehouse_code,
            'on_hand' => (int) $r->quantity_on_hand,
            'reserved' => (int) $r->quantity_reserved,
            'available' => (int) $r->quantity_on_hand - (int) $r->quantity_reserved,
            'reorder_level' => $r->reorder_level === null ? null : (int) $r->reorder_level,
            'is_low' => $r->reorder_level !== null && ((int) $r->quantity_on_hand - (int) $r->quantity_reserved) <= (int) $r->reorder_level,
            'updated_at' => $r->updated_at,
        ]));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** Movement history, newest first (append-only). */
    public function movements(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'product_id' => ['sometimes', 'string', 'size:26'],
            'warehouse_id' => ['sometimes', 'integer'],
            'type' => ['sometimes', Rule::enum(StockMovementMovementType::class)],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = StockMovement::query()
            ->with(['product:id,public_id,sku', 'warehouse:id,code'])
            ->when(isset($filters['product_id']), fn ($q) => $q->whereHas('product', fn ($p) => $p->where('public_id', $filters['product_id'])))
            ->when(isset($filters['warehouse_id']), fn ($q) => $q->where('warehouse_id', $filters['warehouse_id']))
            ->when(isset($filters['type']), fn ($q) => $q->where('movement_type', $filters['type']))
            ->when(isset($filters['from']), fn ($q) => $q->where('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->where('created_at', '<=', $filters['to']))
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'product_id' => $m->product?->public_id,
                'sku' => $m->product?->sku,
                'warehouse_id' => $m->warehouse_id,
                'warehouse_code' => $m->warehouse?->code,
                'type' => $m->movement_type->value,
                'quantity' => $m->quantity,
                'on_hand_after' => $m->on_hand_after,
                'reserved_after' => $m->reserved_after,
                'reference_type' => $m->reference_type,
                'reference_id' => $m->reference_id,
                'note' => $m->note,
                'created_by' => $m->created_by,
                'created_at' => $m->created_at->toIso8601String(),
            ]);

        return ApiResponse::success(JsonResource::collection($page));
    }

    /**
     * Stock in (receive) or adjustment. Needs the Idempotency-Key header: the same key returns the
     * first movement, the same key with a different body is 409 DUPLICATE_REQUEST.
     */
    public function adjust(Request $request): JsonResponse
    {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        if (strlen($idempotencyKey) < 16 || strlen($idempotencyKey) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                'Idempotency-Key' => [__('inventory.idempotency_key_required')],
            ]);
        }

        $data = $request->validate([
            'type' => ['required', Rule::in(['stock_in', 'adjustment'])],
            'product_id' => ['required', 'string', 'size:26', Rule::exists('products', 'public_id')],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'quantity' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'],
            'reason' => ['required_if:type,adjustment', 'nullable', 'string', 'max:255'],
        ]);

        $product = Product::query()->where('public_id', $data['product_id'])->firstOrFail();
        $warehouse = Warehouse::query()->findOrFail($data['warehouse_id']);
        // Scope the key to the staff member so two people cannot collide by accident.
        $key = 'admin:'.hash('sha256', $request->user()?->getAuthIdentifier().':'.$idempotencyKey);
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;

        $movement = $data['type'] === 'stock_in'
            ? $this->stock->receive($product, $warehouse, (int) $data['quantity'], $reason, $key)
            : $this->stock->adjust($product, $warehouse, (int) $data['quantity'], (string) $reason, $key);

        if ($movement->wasRecentlyCreated) {
            $this->audit->record('inventory.'.$movement->movement_type->value, $product, after: [
                'warehouse_id' => $warehouse->id,
                'quantity' => $movement->quantity,
                'on_hand_after' => $movement->on_hand_after,
                'reason' => $movement->note,
            ]);
        }

        return ApiResponse::success([
            'id' => $movement->id,
            'type' => $movement->movement_type->value,
            'quantity' => $movement->quantity,
            'on_hand_after' => $movement->on_hand_after,
            'reserved_after' => $movement->reserved_after,
        ], status: $movement->wasRecentlyCreated ? 201 : 200);
    }

    /** Sets or clears the reorder level used by the StockLow event. */
    public function reorderLevel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'string', 'size:26', Rule::exists('products', 'public_id')],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'reorder_level' => ['present', 'nullable', 'integer', 'between:0,1000000'],
        ]);

        $product = Product::query()->where('public_id', $data['product_id'])->firstOrFail();
        $warehouse = Warehouse::query()->findOrFail($data['warehouse_id']);
        $level = $data['reorder_level'] === null ? null : (int) $data['reorder_level'];

        $this->stock->setReorderLevel($product, $warehouse, $level);
        $this->audit->record('inventory.reorder_level', $product, after: ['warehouse_id' => $warehouse->id, 'reorder_level' => $level]);

        return ApiResponse::success(['product_id' => $product->public_id, 'warehouse_id' => $warehouse->id, 'reorder_level' => $level]);
    }
}
