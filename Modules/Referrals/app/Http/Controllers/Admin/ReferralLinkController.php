<?php

namespace Modules\Referrals\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Referrals\Http\Resources\ReferralLinkResource;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\ReferralLinkService;
use Modules\Referrals\Services\ReferralStatsService;

/** Referral links in the admin panel (referral_links.view, referral_links.disable). */
class ReferralLinkController extends Controller
{
    public function __construct(private readonly ReferralLinkService $links) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:active,disabled'],
            'reseller_id' => ['sometimes', 'string', 'size:26'],
            'product_id' => ['sometimes', 'string', 'size:26'],
            'q' => ['sometimes', 'string', 'max:20'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = ReferralLink::query()
            ->with(['product:id,public_id,sku,slug', 'resellerProfile.user:id,public_id,name'])
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['reseller_id']), fn ($q) => $q->whereHas('resellerProfile.user', fn ($u) => $u->where('public_id', $filters['reseller_id'])))
            ->when(isset($filters['product_id']), fn ($q) => $q->whereHas('product', fn ($p) => $p->where('public_id', $filters['product_id'])))
            ->when(isset($filters['q']), fn ($q) => $q->where('short_code', strtoupper((string) $filters['q'])))
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        $page->setCollection($page->getCollection()->map(fn (ReferralLink $l) => $this->present($l)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function disable(Request $request, string $linkId): JsonResponse
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $link = $this->links->disable($this->find($linkId), 'admin', $this->actor($request), $data['reason'] ?? null);

        return ApiResponse::success($this->present($link->load(['product:id,public_id,sku,slug', 'resellerProfile.user:id,public_id,name'])));
    }

    public function enable(Request $request, string $linkId): JsonResponse
    {
        $link = $this->links->enable($this->find($linkId), 'admin', $this->actor($request));

        return ApiResponse::success($this->present($link->load(['product:id,public_id,sku,slug', 'resellerProfile.user:id,public_id,name'])));
    }

    public function stats(Request $request, string $linkId): JsonResponse
    {
        $request->validate(['days' => ['sometimes', 'integer', 'between:1,365']]);

        return ApiResponse::success(app(ReferralStatsService::class)->forLink($this->find($linkId), (int) $request->query('days', '30')));
    }

    private function find(string $linkId): ReferralLink
    {
        return ReferralLink::query()->where('public_id', $linkId)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(ReferralLink $link): array
    {
        return [
            'id' => $link->public_id,
            'reseller' => ['id' => $link->resellerProfile?->user?->public_id, 'name' => $link->resellerProfile?->user?->name],
            'product' => ['id' => $link->product?->public_id, 'sku' => $link->product?->sku],
            'short_code' => $link->short_code,
            'url' => ReferralLinkResource::url($link->product->slug ?? '', $link->short_code),
            'status' => $link->status->value,
            'disabled_by_type' => $link->disabled_by_type,
            'disabled_at' => $link->disabled_at?->toIso8601String(),
            'clicks_count' => $link->clicks_count,
            'orders_count' => $link->orders_count,
            'created_at' => $link->created_at->toIso8601String(),
        ];
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
