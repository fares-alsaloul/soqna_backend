<?php

namespace Modules\Shipping\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Models\Payment;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\ShipmentService;

/**
 * Shipments in the admin panel (shipping.manage: store admin, orders officer, warehouse staff). The store is the
 * only party that delivers (D-01): no marketer has any route here.
 *
 * POST /admin/shipments/{id}/events is the operational entry point. Status events move the order through
 * OrderStateMachine (the shipment follows it); note events only record. COD delivery is recorded through the COD
 * collection (D-107), never here.
 */
class ShipmentController extends Controller
{
    private const STATUS_EVENTS = ['preparing', 'out_for_delivery', 'delivered', 'refused', 'returned_to_warehouse'];

    public function __construct(private readonly ShipmentService $shipments, private readonly OrderStateMachine $machine) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(ShipmentStatus::class)],
            'q' => ['sometimes', 'string', 'max:26'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = Shipment::query()
            ->with('order:id,public_id,status,payment_method')
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['q']), fn ($q) => $q->whereHas('order', fn ($o) => $o->where('public_id', 'like', '%'.addcslashes(strtoupper((string) $data['q']), '%_\\'))))
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        $page->setCollection($page->getCollection()->map(fn (Shipment $s) => $this->present($s)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function addEvent(Request $request, int $shipmentId): JsonResponse
    {
        $shipment = Shipment::query()->with('order')->findOrFail($shipmentId);
        $data = $request->validate([
            'type' => ['required', Rule::in([...self::STATUS_EVENTS, ...ShipmentService::NOTE_EVENTS])],
            'note' => [Rule::requiredIf(in_array($request->input('type'), ['note', 'delivery_attempt_failed', 'refused'], true)), 'nullable', 'string', 'max:500'],
            'tracking_number' => [Rule::requiredIf($request->input('type') === 'tracking_updated'), 'nullable', 'string', 'max:100'],
            'items' => ['sometimes', 'array', 'max:100'],
            'items.*.item_id' => ['required_with:items', 'integer', 'distinct'],
            'items.*.sound_quantity' => ['required_with:items', 'integer', 'min:0'],
        ]);
        $staff = $this->staff($request);
        $type = (string) $data['type'];
        $note = isset($data['note']) ? trim((string) $data['note']) : null;
        /** @var Order $order */
        $order = $shipment->order;

        match ($type) {
            'preparing' => $this->machine->transition($order, OrderStatus::Preparing, $staff, $note, byStaff: true),
            'out_for_delivery' => $this->machine->transition($order, OrderStatus::Shipped, $staff, $note, byStaff: true),
            'delivered' => $this->deliver($order, $staff, $note),
            'refused' => $this->machine->transition($order, OrderStatus::DeliveryRefused, $staff, $note, byStaff: true),
            'returned_to_warehouse' => $this->shipments->returnToWarehouse($shipment, $this->soundQuantities($data['items'] ?? []), $note, $staff),
            default => $this->shipments->addNote($shipment, $type, $note, isset($data['tracking_number']) ? trim((string) $data['tracking_number']) : null, $staff),
        };

        return ApiResponse::success($this->present($shipment->refresh()->load('order'), withEvents: true), status: 201);
    }

    /**
     * @param  array<int, array{item_id: int|string, sound_quantity: int|string}>  $items  validated input
     * @return array<int, int> order_item_id => sound quantity
     */
    private function soundQuantities(array $items): array
    {
        $map = [];
        foreach ($items as $item) {
            $map[(int) $item['item_id']] = (int) $item['sound_quantity'];
        }

        return $map;
    }

    /** Wallet-transfer orders are paid before delivery; COD delivery is the COD collection (D-107). */
    private function deliver(Order $order, User $staff, ?string $note): void
    {
        if ($order->payment_method === OrderPaymentMethod::Cod) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'shipping.use_cod_collection');
        }
        if (Payment::query()->where('order_id', $order->id)->first(['id', 'status'])?->status !== PaymentStatus::Paid) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'payments.order_not_awaiting_payment');
        }
        $this->machine->transition($order, OrderStatus::Delivered, $staff, $note, byStaff: true);
    }

    /** @return array<string, mixed> */
    public static function present(Shipment $shipment, bool $withEvents = false): array
    {
        $data = [
            'id' => $shipment->id,
            'order' => $shipment->order === null ? null : ['id' => $shipment->order->public_id, 'status' => $shipment->order->status->value, 'payment_method' => $shipment->order->payment_method->value],
            'status' => $shipment->status->value,
            'tracking_number' => $shipment->tracking_number,
            'warehouse_id' => $shipment->warehouse_id,
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
            'delivered_at' => $shipment->delivered_at?->toIso8601String(),
        ];
        if ($withEvents) {
            $data['events'] = $shipment->shipmentEvents()->orderBy('id')->get(['event_type', 'note', 'created_by', 'occurred_at'])
                ->map(fn ($e) => ['type' => $e->event_type, 'note' => $e->note, 'actor_id' => $e->created_by, 'occurred_at' => $e->occurred_at->toIso8601String()])->all();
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
