<?php

namespace Modules\Currency\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Modules\Currency\Models\BaseExchangeRate;
use Modules\Currency\Services\BaseExchangeRateService;

/**
 * Base exchange rates (D-163): one rate per currency against YER, from which every pair is computed.
 * exchange_rates.manage, like the rest of the rates screen.
 */
class BaseExchangeRateController extends Controller
{
    public function __construct(private readonly BaseExchangeRateService $bases) {}

    /** GET /admin/base-exchange-rates: the history, newest first, with who entered each rate. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'currency' => ['sometimes', 'string', 'size:3'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $page = BaseExchangeRate::query()->with('createdBy:id,name')
            ->when(isset($filters['currency']), fn ($q) => $q->where('currency', strtoupper((string) $filters['currency'])))
            ->orderByDesc('valid_from')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (BaseExchangeRate $b) => $this->present($b)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** GET /admin/base-exchange-rates/current: per currency, the base in force now and the next scheduled one. */
    public function current(): JsonResponse
    {
        $now = now();
        $data = array_map(function (string $code) use ($now) {
            $current = $this->bases->baseAt($code);
            $next = BaseExchangeRate::query()->with('createdBy:id,name')->where('currency', $code)
                ->where('valid_from', '>', $now)->orderBy('valid_from')->first();

            return [
                'currency' => $code,
                'current' => $current === null ? null : $this->present($current->load('createdBy:id,name')),
                'scheduled' => $next === null ? null : $this->present($next),
            ];
        }, $this->bases->baseCurrencies());

        return ApiResponse::success($data);
    }

    /** POST /admin/base-exchange-rates/preview: every pair this rate would produce. Saves nothing. */
    public function preview(Request $request): JsonResponse
    {
        $data = $this->input($request, withSource: false);

        return ApiResponse::success($this->bases->preview(
            $data['currency'], $data['yer_per_unit'], $data['valid_from'], $data['expires_at'],
        ));
    }

    /** POST /admin/base-exchange-rates: saves the rate and computes every pair from it. */
    public function store(Request $request): JsonResponse
    {
        $data = $this->input($request, withSource: true);
        $base = $this->bases->save($data['currency'], $data['yer_per_unit'], (string) $data['source'], $data['valid_from'], $data['expires_at']);

        return ApiResponse::success([
            ...$this->present($base->load('createdBy:id,name')),
            'pairs' => $base->pairs()->map(fn ($r) => ExchangeRateController::present($r))->all(),
        ], status: 201);
    }

    /** @return array{currency: string, yer_per_unit: string, source: ?string, valid_from: ?Carbon, expires_at: Carbon} */
    private function input(Request $request, bool $withSource): array
    {
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'yer_per_unit' => ['required', 'string', 'max:20'],
            'source' => $withSource ? ['required', 'string', 'max:100'] : ['sometimes', 'nullable', 'string', 'max:100'],
            'valid_from' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['required', 'date'],
        ]);

        return [
            'currency' => strtoupper((string) $data['currency']),
            'yer_per_unit' => trim((string) $data['yer_per_unit']),
            'source' => isset($data['source']) ? trim((string) $data['source']) : null,
            'valid_from' => isset($data['valid_from']) ? Carbon::parse((string) $data['valid_from']) : null,
            'expires_at' => Carbon::parse((string) $data['expires_at']),
        ];
    }

    /** @return array<string, mixed> */
    private function present(BaseExchangeRate $b): array
    {
        $now = now();

        return [
            'id' => $b->id,
            'currency' => $b->currency,
            'yer_per_unit' => (string) $b->yer_per_unit,
            'source' => $b->source,
            'valid_from' => $b->valid_from->toIso8601String(),
            'expires_at' => $b->expires_at->toIso8601String(),
            'is_in_force' => $b->valid_from <= $now && $b->expires_at > $now,
            'expires_soon' => $b->expires_at > $now && $b->expires_at <= $now->copy()->addDays(ExchangeRateController::EXPIRY_WARNING_DAYS),
            'created_by' => $b->created_by,
            'created_by_name' => $b->createdBy?->name,
            'created_at' => $b->created_at->toIso8601String(),
        ];
    }
}
