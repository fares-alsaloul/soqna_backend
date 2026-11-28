<?php

namespace Modules\Promotions\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Promotions\Enums\PromoPlacement;
use Modules\Promotions\Http\Resources\PromoAdResource;
use Modules\Promotions\Services\PromoAdFeed;
use Modules\Settings\Services\StoreSettings;

/** GET /promo-ads: the live ads for this shopper (D-162). Public; a bearer token, if sent, means "signed in". */
class PromoAdController extends Controller
{
    public function __construct(private readonly PromoAdFeed $feed) {}

    public function index(Request $request): JsonResponse
    {
        $signedIn = Auth::guard('sanctum')->check();

        return ApiResponse::success(PromoAdResource::collection($this->feed->for($signedIn)));
    }

    /** GET /promo-banners: the home page slider (D-168), highest priority first, with the auto-advance interval. */
    public function banners(Request $request): JsonResponse
    {
        $signedIn = Auth::guard('sanctum')->check();
        $items = PromoAdResource::collection($this->feed->for($signedIn, PromoPlacement::Banner))->resolve($request);

        return ApiResponse::success([
            'interval_seconds' => app(StoreSettings::class)->int('promotions.banner_interval_seconds') ?? 5,
            'items' => array_map(fn (array $i) => array_diff_key($i, array_flip(['frequency', 'frequency_days', 'auto_close_seconds'])), $items),
        ]);
    }
}
