<?php

namespace Modules\Referrals\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Models\ProductCommissionRule;
use Modules\Referrals\Services\CommissionRuleService;

/**
 * Commission rules per product (commission_rules.view to read, commission_rules.manage to change).
 * Marketers never reach these routes (D-86).
 */
class CommissionRuleController extends Controller
{
    public function __construct(private readonly CommissionRuleService $rules) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'product_id' => ['sometimes', 'string', 'size:26'],
            'current_only' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = ProductCommissionRule::query()
            ->with('product:id,public_id,sku')
            ->when(isset($filters['product_id']), fn ($q) => $q->whereHas('product', fn ($p) => $p->where('public_id', $filters['product_id'])))
            ->when($request->boolean('current_only'), fn ($q) => $q->whereNull('superseded_at'))
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        $page->setCollection($page->getCollection()->map(fn (ProductCommissionRule $r) => $this->present($r)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** Creates a new version (the first rule of a product is version 1). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'string', 'size:26', Rule::exists('products', 'public_id')],
            'commission_type' => ['required', Rule::enum(Type::class)],
            'base_amount_yer' => ['nullable', 'string', 'max:20'],
            'rate_percent' => ['nullable', 'string', 'max:10'],
            'manual_amounts' => ['sometimes', 'array', 'max:5'],
            'manual_amounts.*.currency' => ['required', 'string', 'size:3', 'distinct'],
            'manual_amounts.*.amount' => ['required', 'string', 'max:20'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $rule = $this->rules->createVersion(
            Product::query()->where('public_id', $data['product_id'])->firstOrFail(),
            Type::from((string) $data['commission_type']),
            $data['base_amount_yer'] ?? null,
            $data['rate_percent'] ?? null,
            $this->manual($data['manual_amounts'] ?? []),
            isset($data['starts_at']) ? Carbon::parse((string) $data['starts_at']) : null,
            isset($data['ends_at']) ? Carbon::parse((string) $data['ends_at']) : null,
            $this->actor($request),
        );

        return ApiResponse::success($this->present($rule->load('product:id,public_id,sku')), status: 201);
    }

    /** What a fixed amount would pay in each active currency now (manual, converted, or unavailable). */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'base_amount_yer' => ['required', 'string', 'regex:/^\d{1,16}$/'],
            'manual_amounts' => ['sometimes', 'array', 'max:5'],
            'manual_amounts.*.currency' => ['required', 'string', 'size:3', 'distinct'],
            'manual_amounts.*.amount' => ['required', 'string', 'max:20'],
        ]);

        return ApiResponse::success($this->rules->previewFixed((string) $data['base_amount_yer'], $this->manual($data['manual_amounts'] ?? [])));
    }

    public function pause(Request $request, ProductCommissionRule $rule): JsonResponse
    {
        return ApiResponse::success($this->present($this->rules->pause($rule, $this->actor($request))->load('product:id,public_id,sku')));
    }

    public function resume(Request $request, ProductCommissionRule $rule): JsonResponse
    {
        return ApiResponse::success($this->present($this->rules->resume($rule, $this->actor($request))->load('product:id,public_id,sku')));
    }

    /**
     * @param  list<array{currency: string, amount: string}>|array<int, mixed>  $rows
     * @return array<string, string>
     */
    private function manual(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[strtoupper((string) $row['currency'])] = (string) $row['amount'];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function present(ProductCommissionRule $rule): array
    {
        return [
            'id' => $rule->id,
            'product_id' => $rule->product?->public_id,
            'sku' => $rule->product?->sku,
            'version' => $rule->version,
            'commission_type' => $rule->commission_type->value,
            'base_amount_yer' => $rule->base_amount_yer,
            'rate_percent' => $rule->rate_percent,
            'manual_amounts' => collect($this->rules->manualAmounts($rule))
                ->map(fn ($amount, $currency) => ['amount' => (string) $amount, 'currency' => $currency])->values()->all(),
            'starts_at' => $rule->starts_at?->toIso8601String(),
            'ends_at' => $rule->ends_at?->toIso8601String(),
            'is_active' => $rule->is_active,
            'is_current' => $rule->superseded_at === null,
            'superseded_at' => $rule->superseded_at?->toIso8601String(),
            'created_by' => $rule->created_by,
            'created_at' => $rule->created_at->toIso8601String(),
        ];
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
