<?php

namespace Modules\Currency\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Currency\Models\ExchangeRate;
use Modules\Currency\Services\ExchangeRateService;

/**
 * Exchange rates in the admin panel (exchange_rates.manage: System Admin and Finance, permissions-matrix.md).
 *
 * Read-only since D-163: pairs are computed from base rates (BaseExchangeRateController). Rows entered by hand
 * before D-163 stay as history ("manual").
 */
class ExchangeRateController extends Controller
{
    /** Rates expiring within this many days are flagged (D-60: warn before expiry). */
    public const EXPIRY_WARNING_DAYS = 3;

    public function __construct(private readonly ExchangeRateService $rates) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from_currency' => ['sometimes', 'string', 'size:3'],
            'to_currency' => ['sometimes', 'string', 'size:3'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = ExchangeRate::query()->with('createdBy:id,name')
            ->when(isset($filters['from_currency']), fn ($q) => $q->where('from_currency', strtoupper((string) $filters['from_currency'])))
            ->when(isset($filters['to_currency']), fn ($q) => $q->where('to_currency', strtoupper((string) $filters['to_currency'])))
            ->orderBy('from_currency')->orderBy('to_currency')->orderByDesc('valid_from')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        $page->setCollection($page->getCollection()->map(fn (ExchangeRate $r) => self::present($r)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** The rate in force now for each pair, or null (no conversion possible). */
    public function current(): JsonResponse
    {
        $pairs = ExchangeRate::query()->select(['from_currency', 'to_currency'])->distinct()->get();

        $data = $pairs->map(function (ExchangeRate $pair) {
            $rate = $this->rates->rateAt($pair->from_currency, $pair->to_currency);

            return [
                'from_currency' => $pair->from_currency,
                'to_currency' => $pair->to_currency,
                'rate' => $rate === null ? null : self::present($rate->load('createdBy:id,name')),
            ];
        })->values()->all();

        return ApiResponse::success($data);
    }

    /** @return array<string, mixed> */
    public static function present(ExchangeRate $rate): array
    {
        $now = now();

        return [
            'id' => $rate->id,
            'from_currency' => $rate->from_currency,
            'to_currency' => $rate->to_currency,
            'rate' => $rate->rate,
            'source' => $rate->source,
            'origin' => $rate->origin ?? ExchangeRate::ORIGIN_MANUAL,
            'base_exchange_rate_id' => $rate->base_exchange_rate_id,
            'valid_from' => $rate->valid_from->toIso8601String(),
            'expires_at' => $rate->expires_at->toIso8601String(),
            'is_in_force' => $rate->valid_from <= $now && $rate->expires_at > $now,
            'expires_soon' => $rate->expires_at > $now && $rate->expires_at <= $now->copy()->addDays(self::EXPIRY_WARNING_DAYS),
            'created_by' => $rate->created_by,
            'created_by_name' => $rate->createdBy?->name,
            'created_at' => $rate->created_at->toIso8601String(),
        ];
    }
}
