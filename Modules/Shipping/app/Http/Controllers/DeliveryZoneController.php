<?php

namespace Modules\Shipping\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;

/**
 * Delivery zones (city + area) and their fees (D-29). Public list for the app; management needs
 * delivery_zones.manage (moved from P15 to P13 with the owner's approval, 2026-11-23: checkout needs it).
 */
class DeliveryZoneController extends Controller
{
    public function __construct(
        private readonly DeliveryFeeService $fees,
        private readonly AuditLogger $audit,
    ) {}

    /** GET /delivery-zones: active zones with their current fee per currency. */
    public function publicIndex(): JsonResponse
    {
        $zones = DeliveryZone::query()->where('is_active', true)->orderBy('sort_order')->orderBy('city')->orderBy('area')->get();

        return ApiResponse::success($zones->map(fn (DeliveryZone $z) => [
            'id' => $z->id, 'city' => $z->city, 'area' => $z->area, 'fees' => $this->fees->currentFees($z),
        ])->values()->all());
    }

    public function index(): JsonResponse
    {
        $zones = DeliveryZone::query()->orderBy('sort_order')->orderBy('city')->orderBy('area')->get();

        return ApiResponse::success($zones->map(fn (DeliveryZone $z) => $this->present($z))->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'city' => ['required', 'string', 'max:100'],
            'area' => ['required', 'string', 'max:100', Rule::unique('delivery_zones')->where('city', $request->input('city'))],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:-32768,32767'],
        ]);

        $zone = DeliveryZone::query()->create($data)->refresh();
        $this->audit->record('delivery_zones.created', $zone, after: $zone->only(['city', 'area', 'is_active']), actor: $this->actor($request));

        return ApiResponse::success($this->present($zone), status: 201);
    }

    public function update(Request $request, DeliveryZone $zone): JsonResponse
    {
        $data = $request->validate([
            'city' => ['sometimes', 'string', 'max:100'],
            'area' => ['sometimes', 'string', 'max:100', Rule::unique('delivery_zones')->where('city', $request->input('city', $zone->city))->ignore($zone->id)],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:-32768,32767'],
        ]);

        $before = $zone->only(['city', 'area', 'is_active', 'sort_order']);
        $zone->fill($data)->save();
        $this->audit->record('delivery_zones.updated', $zone, before: $before, after: $zone->only(['city', 'area', 'is_active', 'sort_order']), actor: $this->actor($request));

        return ApiResponse::success($this->present($zone));
    }

    /** POST /admin/delivery-zones/{zoneId}/fees: a fee per currency, now or scheduled. History is never edited. */
    public function storeFee(Request $request, DeliveryZone $zone): JsonResponse
    {
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'string', 'max:20'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $fee = $this->fees->setFee($zone, strtoupper((string) $data['currency']), (string) $data['amount'],
            isset($data['starts_at']) ? Carbon::parse((string) $data['starts_at']) : null, $this->actor($request));

        return ApiResponse::success([
            'id' => $fee->id, 'currency' => $fee->currency, 'amount' => (string) $fee->amount, 'starts_at' => $fee->starts_at->toIso8601String(),
        ], status: 201);
    }

    /** @return array<string, mixed> */
    private function present(DeliveryZone $zone): array
    {
        return [
            'id' => $zone->id,
            'city' => $zone->city,
            'area' => $zone->area,
            'is_active' => $zone->is_active,
            'sort_order' => $zone->sort_order,
            'fees' => $this->fees->currentFees($zone),
        ];
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
