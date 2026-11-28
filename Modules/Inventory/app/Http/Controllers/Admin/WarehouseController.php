<?php

namespace Modules\Inventory\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Inventory\Http\Requests\Admin\WarehouseRequest;
use Modules\Inventory\Http\Resources\Admin\WarehouseResource;
use Modules\Inventory\Models\Warehouse;

/**
 * Warehouses (inventory.view to read, warehouses.manage to change, per permissions-matrix.md).
 * The default warehouse is the active one with the lowest priority; reservations try warehouses in that order.
 */
class WarehouseController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success(WarehouseResource::collection(Warehouse::query()->orderBy('priority')->orderBy('id')->get()));
    }

    public function show(Warehouse $warehouse): JsonResponse
    {
        return ApiResponse::success(new WarehouseResource($warehouse));
    }

    public function store(WarehouseRequest $request): JsonResponse
    {
        $warehouse = Warehouse::query()->create($request->validated())->refresh();
        $this->audit->record('warehouses.created', $warehouse, after: $warehouse->only(['code', 'name', 'city', 'priority', 'is_active']));

        return ApiResponse::success(new WarehouseResource($warehouse), status: 201);
    }

    public function update(WarehouseRequest $request, Warehouse $warehouse): JsonResponse
    {
        $fields = ['code', 'name', 'city', 'priority', 'is_active'];
        $before = $warehouse->only($fields);
        $warehouse->fill($request->validated())->save();
        $this->audit->record('warehouses.updated', $warehouse, before: $before, after: $warehouse->only($fields));

        return ApiResponse::success(new WarehouseResource($warehouse));
    }

    /** Only a warehouse that never held stock; otherwise deactivate it (history stays). */
    public function destroy(Warehouse $warehouse): JsonResponse
    {
        $used = DB::table('product_stock')->where('warehouse_id', $warehouse->id)->exists()
            || $warehouse->stockMovements()->exists()
            || $warehouse->stockReservations()->exists()
            || $warehouse->shipments()->exists();

        if ($used) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'inventory.warehouse_in_use');
        }

        $before = $warehouse->only(['code', 'name']);
        $warehouse->delete();
        $this->audit->record('warehouses.deleted', $warehouse, before: $before);

        return ApiResponse::success();
    }
}
