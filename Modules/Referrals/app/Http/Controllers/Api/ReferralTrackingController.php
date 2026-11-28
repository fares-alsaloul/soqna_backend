<?php

namespace Modules\Referrals\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Catalog\Models\Product;
use Modules\Reels\Models\Reel;
use Modules\Referrals\Enums\ReferralClickEventType;
use Modules\Referrals\Enums\ReferralClickLandingType;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Models\ReferralVisitor;
use Modules\Referrals\Services\AttributionService;
use Modules\Referrals\Services\ShortCodeGenerator;
use Modules\Referrals\Services\VisitorService;

/**
 * Public referral tracking for the app and the landing page (no authentication; a bearer token is used when sent).
 * Responses never say why a click did not qualify, so the rules cannot be probed.
 */
class ReferralTrackingController extends Controller
{
    public function __construct(
        private readonly VisitorService $visitors,
        private readonly AttributionService $attribution,
    ) {}

    /** POST /referrals/visitors: a new anonymous visitor token (store it in secure storage). */
    public function visitor(): JsonResponse
    {
        return ApiResponse::success(['visitor_token' => $this->visitors->create()['token']], status: 201);
    }

    /** POST /referrals/visits: the product page was shown after opening a referral link. */
    public function visit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'link_code' => ['required', 'string', 'max:64'],
            'product_id' => ['required', 'string', 'size:26'],
            'visitor_token' => ['sometimes', 'nullable', 'string', 'max:64'],
            'landing_type' => ['sometimes', 'in:product,reel'],
            'reel_id' => ['required_if:landing_type,reel', 'nullable', 'string', 'size:26'],
            'source_platform' => ['sometimes', 'nullable', 'string', 'max:50'],
            'utm_source' => ['sometimes', 'nullable', 'string', 'max:100'],
            'utm_medium' => ['sometimes', 'nullable', 'string', 'max:100'],
            'utm_campaign' => ['sometimes', 'nullable', 'string', 'max:100'],
            'referrer_url' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $product = Product::query()->where('public_id', $data['product_id'])->firstOrFail();
        [$visitor, $token] = $this->visitorFor($request, $data['visitor_token'] ?? null);
        $link = $this->findLink((string) $data['link_code']);

        if ($link !== null) {
            $landing = ($data['landing_type'] ?? 'product') === 'reel' ? ReferralClickLandingType::Reel : ReferralClickLandingType::Product;
            $reelId = $landing === ReferralClickLandingType::Reel
                ? Reel::query()->where('public_id', $data['reel_id'])->value('id')
                : null;

            if ($landing === ReferralClickLandingType::Product || $reelId !== null) {
                $this->attribution->recordVisit($link, $product, $visitor, $this->user($request), $landing, $reelId, $this->context($request, $data));
            }
        }

        // Same answer whether or not the click qualified.
        return ApiResponse::success(['visitor_token' => $token, 'product_id' => $product->public_id]);
    }

    /** POST /referrals/redeem-code: a marketer code typed by hand (iOS after install, or any time). */
    public function redeem(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'visitor_token' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        [$visitor, $token] = $this->visitorFor($request, $data['visitor_token'] ?? null);
        $result = $this->attribution->redeemCode((string) $data['code'], $visitor, $this->user($request), $this->context($request, []));

        return ApiResponse::success([
            'visitor_token' => $token,
            'product_id' => $result['link']->product?->public_id,
            'product_slug' => $result['link']->product?->slug,
        ]);
    }

    /**
     * POST /referrals/install-referrer: the Google Play Install Referrer string after install (Android, D-12).
     * The landing page puts the short code in the store link as "r=SQ-XXXXX"; the app forwards the referrer.
     */
    public function installReferrer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'referrer' => ['required', 'string', 'max:1000'],
            'visitor_token' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        parse_str((string) $data['referrer'], $params);
        $code = is_string($params['r'] ?? null) ? $params['r'] : (is_string($params['souqna_ref'] ?? null) ? $params['souqna_ref'] : null);

        [$visitor, $token] = $this->visitorFor($request, $data['visitor_token'] ?? null);
        $link = $code === null ? null : $this->findLink($code);

        if ($link !== null && $link->product !== null) {
            $this->attribution->recordVisit($link, $link->product, $visitor, $this->user($request), ReferralClickLandingType::Product, null,
                $this->context($request, ['source_platform' => 'play_install_referrer']), ReferralClickEventType::InstallReferrer);
        }

        return ApiResponse::success([
            'visitor_token' => $token,
            'product_id' => $link?->product?->public_id,
            'product_slug' => $link?->product?->slug,
        ]);
    }

    /** @return array{0: ReferralVisitor, 1: string|null} the visitor, and its token when a new one was created */
    private function visitorFor(Request $request, ?string $token): array
    {
        $visitor = $this->visitors->find($token);
        $newToken = null;
        if ($visitor === null) {
            ['visitor' => $visitor, 'token' => $newToken] = $this->visitors->create();
        }

        $user = $this->user($request);
        if ($user !== null) {
            $this->visitors->linkToUser($visitor, $user);
        }

        return [$visitor, $newToken ?? $token];
    }

    private function findLink(string $code): ?ReferralLink
    {
        $query = ReferralLink::query()->with(['resellerProfile.user', 'product']);

        return str_starts_with(strtoupper(trim($code)), 'SQ')
            ? $query->where('short_code', ShortCodeGenerator::normalize($code))->first()
            : $query->where('token', $code)->first();
    }

    private function user(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User ? $user : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private function context(Request $request, array $data): array
    {
        return [
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'source_platform' => isset($data['source_platform']) ? (string) $data['source_platform'] : null,
            'utm_source' => isset($data['utm_source']) ? (string) $data['utm_source'] : null,
            'utm_medium' => isset($data['utm_medium']) ? (string) $data['utm_medium'] : null,
            'utm_campaign' => isset($data['utm_campaign']) ? (string) $data['utm_campaign'] : null,
            'referrer_url' => isset($data['referrer_url']) ? (string) $data['referrer_url'] : null,
        ];
    }
}
