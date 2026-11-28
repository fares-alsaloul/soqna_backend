<?php

namespace Modules\Referrals\LinkPreview;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Enums\ReferralClickLandingType;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\AttributionService;
use Modules\Referrals\Services\VisitorService;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * GET /p/{slug}?r={short-code}&lang=&cur= — the shared product link (06-links.md).
 *
 * With the app installed, App Links / Universal Links open the app before this page loads. Without it:
 * a read-only product page (no web shop, D-10) with Open Graph tags (D-11).
 *
 * Preview fetchers (CrawlerDetector) get the page only. A person who is served the page has arrived at the product
 * page (D-13), so the visit is recorded through the P12 click service, which applies its own rules (duplicates,
 * bots, active link and marketer). The page is the same either way.
 */
class LinkPreviewController extends Controller
{
    public const VISITOR_COOKIE = 'sq_vt';

    private const VISITOR_COOKIE_DAYS = 365;

    public function __construct(
        private readonly LinkPreviewService $preview,
        private readonly CrawlerDetector $crawlers,
        private readonly VisitorService $visitors,
        private readonly AttributionService $attribution,
        private readonly StoreLinks $stores,
    ) {}

    public function show(Request $request, string $slug): Response
    {
        $page = $this->preview->build($request, $slug);
        $productId = $page['_product_id'];
        $link = $page['_link'];
        unset($page['_product_id'], $page['_link']);

        $cookie = null;
        if (is_int($productId) && $link instanceof ReferralLink && ! $this->crawlers->isCrawler($request->userAgent())) {
            $product = Product::query()->find($productId);
            if ($product !== null) {
                $cookie = $this->recordVisit($request, $link, $product);
            }
        }

        $page['stores'] = $this->stores->for($page['short_code']);

        $response = response()
            ->view('referrals::link-preview.product', ['page' => $page], $page['available'] ? 200 : 404)
            ->header('Content-Language', (string) $page['locale'])
            // Pages carry the referral code: never let a shared cache mix codes.
            ->header('Cache-Control', 'private, max-age=300')
            ->header('X-Robots-Tag', 'noindex');

        return $cookie === null ? $response : $response->withCookie($cookie);
    }

    /** Records the arrival and returns the visitor cookie to set when a new visitor was created. */
    private function recordVisit(Request $request, ReferralLink $link, Product $product): ?Cookie
    {
        $token = $request->cookie(self::VISITOR_COOKIE);
        $visitor = $this->visitors->find(is_string($token) ? $token : null);
        $newToken = null;
        if ($visitor === null) {
            ['visitor' => $visitor, 'token' => $newToken] = $this->visitors->create();
        }

        $this->attribution->recordVisit($link, $product, $visitor, null, ReferralClickLandingType::Product, null, [
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'source_platform' => 'web_landing',
            'utm_source' => is_string($request->query('utm_source')) ? $request->query('utm_source') : null,
            'utm_medium' => is_string($request->query('utm_medium')) ? $request->query('utm_medium') : null,
            'utm_campaign' => is_string($request->query('utm_campaign')) ? $request->query('utm_campaign') : null,
            'referrer_url' => $request->headers->get('referer'),
        ]);

        return $newToken === null ? null : cookie(
            self::VISITOR_COOKIE, $newToken, self::VISITOR_COOKIE_DAYS * 24 * 60,
            '/', null, $request->isSecure() || app()->isProduction(), true, false, 'lax',
        );
    }
}
