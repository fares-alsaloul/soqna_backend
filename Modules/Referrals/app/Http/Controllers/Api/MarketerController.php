<?php

namespace Modules\Referrals\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Http\Resources\ProductSummaryResource;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PublicCatalog;
use Modules\Referrals\Http\Resources\ReferralLinkResource;
use Modules\Referrals\LinkPreview\LinkPreviewService;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\MarketingCatalog;
use Modules\Referrals\Services\ReferralLinkService;
use Modules\Referrals\Services\ReferralStatsService;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Resellers\Services\ResellerEligibility;

/**
 * Marketer area (route middleware reseller.active): products to promote and own referral links.
 * Every query is scoped to the signed-in marketer's profile; another marketer's link returns 404.
 * Nothing here takes a price: the unified price applies (D-80; a "price" field is ignored).
 */
class MarketerController extends Controller
{
    public function __construct(
        private readonly MarketingCatalog $marketing,
        private readonly PublicCatalog $catalog,
        private readonly ReferralLinkService $links,
        private readonly ResellerEligibility $eligibility,
    ) {}

    public function products(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,50'], 'q' => ['sometimes', 'string', 'max:100']]);
        $currency = $this->displayCurrency($request);

        $page = $this->marketing->products($currency)
            ->when($request->filled('q'), fn ($q) => $q->whereHas('productTranslations', fn ($t) => $t->where('name', 'like', '%'.addcslashes((string) $request->query('q'), '%_\\').'%')))
            ->orderByDesc('products.id')
            ->paginate((int) $request->query('per_page', '20'));

        $profile = $this->profile($request);
        $linked = ReferralLink::query()->where('reseller_profile_id', $profile->id)
            ->whereIn('product_id', $page->getCollection()->pluck('id'))->pluck('public_id', 'product_id');

        $page->setCollection($page->getCollection()->map(fn (Product $p) => [
            'product' => (new ProductSummaryResource($p))->resolve($request),
            'commission' => $this->marketing->commission($p, $currency),
            'link_id' => $linked->get($p->id),
        ]));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function product(Request $request, string $productId): JsonResponse
    {
        $currency = $this->displayCurrency($request);
        /** @var Product $product */
        $product = $this->marketing->products($currency)->where('products.public_id', $productId)->firstOrFail();

        return ApiResponse::success([
            'product' => (new ProductSummaryResource($product))->resolve($request),
            'commission' => $this->marketing->commission($product, $currency),
            'link_id' => ReferralLink::query()->where('reseller_profile_id', $this->profile($request)->id)->where('product_id', $product->id)->value('public_id'),
        ]);
    }

    /** Idempotent: the same marketer and product always get the same link (200 when it already existed). */
    public function storeLink(Request $request): JsonResponse
    {
        $data = $request->validate(['product_id' => ['required', 'string', 'size:26']]);
        $product = Product::query()->where('public_id', $data['product_id'])->firstOrFail();

        $link = $this->links->linkFor($this->profile($request), $product);

        return ApiResponse::success($this->present($request, $link), status: $link->wasRecentlyCreated ? 201 : 200);
    }

    public function links(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', 'in:active,disabled'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);
        $this->displayCurrency($request);

        $page = ReferralLink::query()
            ->where('reseller_profile_id', $this->profile($request)->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->with(['product' => fn ($q) => $q->with($this->catalog->relations())])
            ->orderByDesc('id')
            ->paginate((int) $request->query('per_page', '20'));

        return ApiResponse::success(ReferralLinkResource::collection($page));
    }

    public function link(Request $request, string $linkId): JsonResponse
    {
        return ApiResponse::success($this->present($request, $this->ownLink($request, $linkId)));
    }

    public function disable(Request $request, string $linkId): JsonResponse
    {
        $link = $this->links->disable($this->ownLink($request, $linkId), 'reseller', $this->user($request));

        return ApiResponse::success($this->present($request, $link));
    }

    public function enable(Request $request, string $linkId): JsonResponse
    {
        $link = $this->links->enable($this->ownLink($request, $linkId), 'reseller', $this->user($request));

        return ApiResponse::success($this->present($request, $link));
    }

    /**
     * Everything the app needs to share a link (P12b task 2): full URL, short code, translated share text, and the
     * same preview data the landing page gives to WhatsApp and Facebook. Owner only.
     */
    public function share(Request $request, string $linkId): JsonResponse
    {
        $link = $this->ownLink($request, $linkId);
        $presented = $this->present($request, $link)->resolve($request);

        $slug = (string) ($link->product->slug ?? '');
        $sub = Request::create('/p/'.$slug, 'GET', array_filter([
            'r' => $link->short_code,
            'lang' => app()->getLocale(),
            'cur' => is_string($request->query('currency')) ? $request->query('currency') : null,
        ]));
        $page = app(LinkPreviewService::class)->build($sub, $slug);

        return ApiResponse::success([
            'url' => $presented['url'],
            'short_code' => $link->short_code,
            'share_text' => $presented['share_text'],
            'status' => $link->status->value,
            'preview' => [
                'title' => $page['title'],
                'description' => $page['description'],
                'image_url' => $page['image']['url'] ?? null,
                'price' => $page['price'] ?? null,
                'site_name' => $page['site_name'],
            ],
        ]);
    }

    public function stats(Request $request, string $linkId): JsonResponse
    {
        $request->validate(['days' => ['sometimes', 'integer', 'between:1,365']]);

        return ApiResponse::success(app(ReferralStatsService::class)->forLink($this->ownLink($request, $linkId), (int) $request->query('days', '30')));
    }

    /** D-35: counts only, never who the customers are. */
    public function linkedCustomers(Request $request): JsonResponse
    {
        return ApiResponse::success(app(ReferralStatsService::class)->linkedCustomers($this->profile($request)));
    }

    /** D-45: an estimate on the server, not a balance. Final commission depends on payment, delivery and returns. */
    public function commissionEstimate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'string', 'size:26'],
            'quantity' => ['required', 'integer', 'between:1,1000'],
            'currency' => ['sometimes', 'string', 'size:3'],
        ]);
        $currency = $this->displayCurrency($request);
        /** @var Product $product */
        $product = $this->marketing->products($currency)->where('products.public_id', $data['product_id'])->firstOrFail();
        $commission = $this->marketing->commission($product, $currency);

        $total = null;
        if ($commission !== null && $commission['amount_per_unit'] !== null) {
            $unit = $commission['amount_per_unit']['amount'];
            $decimals = str_contains($unit, '.') ? strlen($unit) - strpos($unit, '.') - 1 : 0;
            // D-65: the per-unit amount (already rounded) × the quantity.
            $total = ['amount' => bcmul($unit, (string) $data['quantity'], $decimals), 'currency' => $currency];
        }

        return ApiResponse::success([
            'estimated_total' => $total,
            'per_unit' => $commission['amount_per_unit'] ?? null,
            'note' => __('referrals.estimate_note'),
        ]);
    }

    private function present(Request $request, ReferralLink $link): ReferralLinkResource
    {
        $currency = $this->displayCurrency($request);
        $link->setRelation('product', $this->catalog->products($currency)->whereKey($link->product_id)->first() ?? $link->product);

        return new ReferralLinkResource($link);
    }

    private function ownLink(Request $request, string $linkId): ReferralLink
    {
        return ReferralLink::query()->where('public_id', $linkId)->where('reseller_profile_id', $this->profile($request)->id)->firstOrFail();
    }

    private function displayCurrency(Request $request): string
    {
        $currency = $this->catalog->currency($request);
        $request->attributes->set(PublicPresenter::CURRENCY_ATTRIBUTE, $currency);

        return $currency->code;
    }

    private function profile(Request $request): ResellerProfile
    {
        // The reseller.active middleware guarantees an active profile.
        $profile = $this->eligibility->activeProfile($this->user($request));
        abort_if($profile === null, 403);

        return $profile;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
