<?php

namespace Modules\Referrals\LinkPreview;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\ProductImageService;
use Modules\Catalog\Services\PublicCatalog;
use Modules\Catalog\Support\ProductCacheVersion;
use Modules\Currency\Models\Currency;
use Modules\Referrals\Enums\ReferralLinkStatus;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\ShortCodeGenerator;
use Modules\Resellers\Services\ResellerEligibility;

/**
 * Data for the product landing page and its link preview (P12b, D-11, D-39).
 *
 * Only public content leaves here: image, name, unified price (PricingService via PublicCatalog), short description
 * and the store name. Never the commission, the marketer's identity, an internal id or an admin field.
 */
class LinkPreviewService
{
    public const SUPPORTED_LOCALES = ['ar', 'en']; // D-88

    public const DEFAULT_LOCALE = 'ar';

    public const DESCRIPTION_LENGTH = 180;

    public const CACHE_SECONDS = 300;

    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly ResellerEligibility $eligibility,
    ) {}

    /** @return array<string, mixed> */
    public function build(Request $request, string $slug): array
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        $currency = $this->currency($request);
        $request->attributes->set(PublicPresenter::CURRENCY_ATTRIBUTE, $currency);

        $rawCode = $request->query('r');
        $code = is_string($rawCode) && $rawCode !== '' ? ShortCodeGenerator::normalize($rawCode) : null;
        $link = $code === null ? null : ReferralLink::query()->with('resellerProfile.user')->where('short_code', $code)->first();

        $productId = Product::query()->where('slug', $slug)->value('id');
        $content = $productId === null ? null : $this->content((int) $productId, $request, $currency);

        $base = [
            'locale' => $locale,
            'dir' => $locale === 'ar' ? 'rtl' : 'ltr',
            'og_locale' => $locale === 'ar' ? 'ar_YE' : 'en_US',
            'site_name' => __('link_preview.site_name'),
            // The referral code stays in og:url: Facebook may use og:url as the link people tap (task 3).
            'url' => $this->canonicalUrl($slug, $code, $request),
        ];

        if ($content === null) {
            return $base + [
                'available' => false,
                'title' => __('link_preview.unavailable_title'),
                'description' => __('link_preview.unavailable_description'),
                'image' => $this->fallbackImage(),
                // Kept for an archived or unpriced product of this link; hidden for an unknown slug.
                'short_code' => $productId === null ? null : $this->usableCode($link, (int) $productId),
                '_product_id' => null,
                '_link' => $link,
            ];
        }

        // Note: "+" keeps the first key, so the fallback is set on $content itself.
        $content['image'] ??= $this->fallbackImage();

        return $base + $content + [
            'short_code' => $this->usableCode($link, (int) $productId),
            // Internal: used by the controller to record the visit, never passed to the view.
            '_product_id' => (int) $productId,
            '_link' => $link,
        ];
    }

    /**
     * Product content for one language and currency, cached because preview fetchers have short timeouts (task 8).
     * The key carries the product's cache version, which the Catalog services bump on every product, translation,
     * price or image change. The TTL bounds staleness for what has no event (a scheduled price starting, a category
     * being hidden).
     *
     * @return array<string, mixed>|null null when the product is not available in that currency
     */
    private function content(int $productId, Request $request, Currency $currency): ?array
    {
        $key = sprintf('link_preview.%d.v%d.%s.%s', $productId, ProductCacheVersion::get($productId), app()->getLocale(), $currency->code);

        $cached = Cache::remember($key, self::CACHE_SECONDS, function () use ($productId, $request, $currency): array {
            /** @var Product|null $product */
            $product = $this->catalog->priced($this->catalog->products($currency->code), $currency->code)
                ->whereKey($productId)
                ->with('productImages')
                ->first();

            if ($product === null) {
                return ['available' => false];
            }

            /** @var ProductTranslation|null $t */
            $t = PublicPresenter::translation($product->productTranslations);
            $price = PublicPresenter::money($request, $product->getAttribute('current_price'));
            $summary = $this->plainText($t?->short_description ?: $t?->description);
            $priceLabel = $price === null ? '' : $this->formatPrice($price['amount'], $currency);
            // D-165: the regular price struck through while a discount runs.
            $discount = PublicPresenter::discount($request, $product->getAttribute('current_price'), $product->getAttribute('regular_price'));
            $compareLabel = $discount['compare_at_price'] === null ? '' : $this->formatPrice($discount['compare_at_price']['amount'], $currency);

            return [
                'available' => true,
                'title' => $this->plainText($t?->name) ?: __('link_preview.site_name'),
                'description' => Str::limit(trim($priceLabel.' — '.$summary, ' —'), self::DESCRIPTION_LENGTH, '…'),
                'summary' => Str::limit($summary, 600, '…'),
                'price' => $price,
                'price_label' => $priceLabel,
                'compare_at_label' => $compareLabel,
                'discount_percent' => $discount['discount_percent'],
                'image' => $this->image($product, $t?->name),
            ];
        });

        return $cached['available'] ? $cached : null;
    }

    /** @return array{url: string, type: string, width: int, height: int, alt: string} */
    private function fallbackImage(): array
    {
        return [
            'url' => $this->absolute('/images/link-preview-fallback.png'),
            'type' => 'image/png',
            'width' => 1200,
            'height' => 630,
            'alt' => __('link_preview.site_name'),
        ];
    }

    /** The marketer code is shown only for an active link of this product whose marketer is active (D-55). */
    private function usableCode(?ReferralLink $link, ?int $productId): ?string
    {
        if ($link === null || $link->status !== ReferralLinkStatus::Active) {
            return null;
        }
        if ($productId !== null && $link->product_id !== $productId) {
            return null;
        }

        return $this->eligibility->isActive($link->resellerProfile?->user) ? $link->short_code : null;
    }

    /** @return array{url: string, type: string, width: int, height: int, alt: string}|null */
    private function image(Product $product, ?string $name): ?array
    {
        /** @var ProductImage|null $primary */
        $primary = $product->productImages->firstWhere('is_primary', true) ?? $product->productImages->sortBy('sort_order')->first();
        if ($primary === null) {
            return null;
        }

        $url = PublicPresenter::url(ProductImageService::variantPaths($primary->path)['og']);

        return [
            'url' => $this->absolute((string) $url),
            'type' => 'image/jpeg', // P09 og variant
            'width' => 1200,
            'height' => 630,
            'alt' => $this->plainText($name) ?: __('link_preview.site_name'),
        ];
    }

    private function canonicalUrl(string $slug, ?string $code, Request $request): string
    {
        $query = array_filter([
            'r' => $code,
            'lang' => in_array($request->query('lang'), self::SUPPORTED_LOCALES, true) ? $request->query('lang') : null,
            'cur' => is_string($request->query('cur')) ? strtoupper($request->query('cur')) : null,
        ]);

        return config('souqna.referrals.share_base_url').'/p/'.rawurlencode($slug).($query === [] ? '' : '?'.http_build_query($query));
    }

    private function locale(Request $request): string
    {
        $lang = $request->query('lang');
        if (is_string($lang) && in_array($lang, self::SUPPORTED_LOCALES, true)) {
            return $lang;
        }

        // Link previews are fetched without the sharer's language: Arabic unless the browser asks for English.
        return $request->getPreferredLanguage(self::SUPPORTED_LOCALES) === 'en' && $request->headers->has('Accept-Language')
            ? 'en'
            : self::DEFAULT_LOCALE;
    }

    /** ?cur= when active, else YER (D-39: the preview defaults to Arabic and YER). */
    private function currency(Request $request): Currency
    {
        $code = $request->query('cur');
        $currency = is_string($code) ? Currency::query()->where('code', strtoupper($code))->where('is_active', true)->first() : null;

        return $currency ?? Currency::query()->where('code', 'YER')->firstOrFail();
    }

    private function formatPrice(string $amount, Currency $currency): string
    {
        $decimals = (int) $currency->decimal_places;

        return number_format((float) $amount, $decimals, '.', ',').' '.__('link_preview.currency.'.$currency->code);
    }

    /** Strips HTML and control characters; the view escapes the result again. */
    private function plainText(?string $value): string
    {
        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text)));
    }

    private function absolute(string $url): string
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        return rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
    }
}
