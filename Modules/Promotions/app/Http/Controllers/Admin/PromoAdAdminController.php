<?php

namespace Modules\Promotions\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Promotions\Http\Requests\PromoAdRequest;
use Modules\Promotions\Http\Resources\AdminPromoAdResource;
use Modules\Promotions\Models\PromoAd;
use Modules\Promotions\Services\PromoAdService;

/** Promo ads in the admin panel (D-162). Every route needs promotions.manage. */
class PromoAdAdminController extends Controller
{
    public function __construct(private readonly PromoAdService $ads) {}

    /** GET /admin/promo-ads: highest priority first; filter by status. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['active', 'scheduled', 'expired', 'disabled'])],
            'placement' => ['sometimes', Rule::in(['popup', 'banner'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = PromoAd::query()->orderByDesc('priority')->orderByDesc('id')
            ->when($filters['placement'] ?? null, fn ($q, $p) => $q->where('placement', $p));
        $now = now();
        match ($filters['status'] ?? null) {
            'active' => $query->live($now),
            'scheduled' => $query->where('is_active', true)->where('starts_at', '>', $now),
            'expired' => $query->where('is_active', true)->whereNotNull('ends_at')->where('ends_at', '<=', $now),
            'disabled' => $query->where('is_active', false),
            default => null,
        };

        return ApiResponse::success(AdminPromoAdResource::collection($query->paginate((int) ($filters['per_page'] ?? 20))));
    }

    /** POST /admin/promo-ads (multipart): fields, the Arabic image and an optional English image. */
    public function store(PromoAdRequest $request): JsonResponse
    {
        /** @var User $staff */
        $staff = $request->user();
        /** @var UploadedFile $image */
        $image = $request->file('image');
        $imageEn = $request->file('image_en');

        $ad = $this->ads->create($staff, $request->safe()->except(['image', 'image_en', 'remove_image_en']), $image, $imageEn instanceof UploadedFile ? $imageEn : null);

        return ApiResponse::success(new AdminPromoAdResource($ad), status: 201);
    }

    /** GET /admin/promo-ads/{promoAdId} */
    public function show(string $promoAdId): JsonResponse
    {
        return ApiResponse::success(new AdminPromoAdResource($this->find($promoAdId)));
    }

    /** PATCH /admin/promo-ads/{promoAdId} (JSON): any field; remove_image_en drops the English image. */
    public function update(PromoAdRequest $request, string $promoAdId): JsonResponse
    {
        /** @var User $staff */
        $staff = $request->user();

        return ApiResponse::success(new AdminPromoAdResource($this->ads->update($staff, $this->find($promoAdId), $request->validated())));
    }

    /** POST /admin/promo-ads/{promoAdId}/image (multipart): replaces the Arabic or English image. */
    public function image(Request $request, string $promoAdId): JsonResponse
    {
        $kb = (int) config('promotions.images.max_kilobytes');
        $request->validate([
            'lang' => ['required', Rule::in(['ar', 'en'])],
            'image' => ['required', 'file', 'mimes:jpeg,png,webp', "max:$kb"],
        ]);
        /** @var User $staff */
        $staff = $request->user();
        /** @var UploadedFile $file */
        $file = $request->file('image');

        return ApiResponse::success(new AdminPromoAdResource($this->ads->replaceImage($staff, $this->find($promoAdId), $file, (string) $request->input('lang'))));
    }

    /** DELETE /admin/promo-ads/{promoAdId}: removes the ad and its images. */
    public function destroy(Request $request, string $promoAdId): JsonResponse
    {
        /** @var User $staff */
        $staff = $request->user();
        $this->ads->delete($staff, $this->find($promoAdId));

        return ApiResponse::success(null);
    }

    private function find(string $id): PromoAd
    {
        return PromoAd::query()->where('public_id', $id)->firstOrFail();
    }
}
