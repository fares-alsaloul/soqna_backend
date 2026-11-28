<?php

namespace Tests\Feature\LinkPreview;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\CommissionRuleService;
use Modules\Referrals\Services\ReferralLinkService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\CatalogFixtures;

/** P12b batch 1: landing page and Open Graph tags (D-11, D-39). */
class LandingPageTest extends AuthTestCase
{
    use CatalogFixtures;

    private Product $product;

    private User $marketer;

    private ReferralLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['souqna.referrals.share_base_url' => 'https://souqna.test', 'app.url' => 'https://souqna.test']);

        $admin = $this->userWithRoles(['system_admin']);
        $this->product = Product::factory()->create(['slug' => 'steel-pot-24', 'status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر ستانلس 24', 'short_description' => 'قدر متين للطبخ اليومي']);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'en', 'name' => 'Steel pot 24', 'short_description' => 'A sturdy pot']);
        ProductImage::factory()->create(['product_id' => $this->product->id, 'path' => 'products/x/abc.webp', 'is_primary' => true]);

        $this->actingAs($admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '15000');
        $this->giveStock($this->product);
        // D-164: SAR is computed: 15000 × 0.0066666667 = 100.0000005 → 100.
        app(ExchangeRateService::class)->record('YER', 'SAR', '0.0066666667', 'x', null, now()->addDays(30));
        app(CommissionRuleService::class)->createVersion($this->product, Type::Fixed, '777', null, ['SAR' => '5.55', 'USD' => '1.11'], null, null, $admin);
        $this->app['auth']->forgetGuards();
        $this->travel(1)->seconds();

        $this->marketer = $this->userWithRoles(['customer', 'reseller'], ['name' => 'المسوّقة سلمى']);
        $application = ResellerApplication::factory()->create(['user_id' => $this->marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::factory()->create(['user_id' => $this->marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->link = app(ReferralLinkService::class)->linkFor($profile, $this->product);
    }

    private function page(string $query = '', array $headers = []): TestResponse
    {
        // The test client always sends Accept-Language: en; an Arabic browser sends ar.
        return $this->get('/p/steel-pot-24'.($query === '' ? '?r='.$this->link->short_code : $query), $headers + ['Accept-Language' => 'ar']);
    }

    /** @return array<string, string> property/name => content */
    private function meta(string $html): array
    {
        preg_match_all('/<meta (?:property|name)="([^"]+)" content="([^"]*)">/u', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $key, $value]) {
            $out[$key] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $out;
    }

    public function test_page_has_every_required_tag_with_product_values(): void
    {
        $response = $this->page()->assertOk()->assertHeader('Content-Language', 'ar');
        $html = (string) $response->getContent();
        $meta = $this->meta($html);

        $this->assertStringContainsString('<html lang="ar" dir="rtl">', $html);
        $this->assertSame('قدر ستانلس 24', $meta['og:title']);
        $this->assertSame('product', $meta['og:type']);
        $this->assertSame('سوقنا', $meta['og:site_name']);
        $this->assertSame('ar_YE', $meta['og:locale']);
        $this->assertStringContainsString('15,000 ر.ي', $meta['og:description']);
        $this->assertStringContainsString('قدر متين', $meta['og:description']);
        $this->assertLessThanOrEqual(181, mb_strlen($meta['og:description']));
        $this->assertSame('15000', $meta['product:price:amount']);
        $this->assertSame('YER', $meta['product:price:currency']);
        $this->assertSame('https://souqna.test/storage/products/x/abc_og.jpg', $meta['og:image']);
        $this->assertSame('1200', $meta['og:image:width']);
        $this->assertSame('630', $meta['og:image:height']);
        $this->assertSame('قدر ستانلس 24', $meta['og:image:alt']);
        $this->assertSame('summary_large_image', $meta['twitter:card']);
        $this->assertSame($meta['og:title'], $meta['twitter:title']);
    }

    public function test_og_url_keeps_the_referral_code(): void
    {
        $meta = $this->meta((string) $this->page()->getContent());

        $this->assertSame('https://souqna.test/p/steel-pot-24?r='.$this->link->short_code, $meta['og:url']);
        // The code is normalised, so a lower-case code shared by hand still works.
        $meta = $this->meta((string) $this->page('?r='.strtolower($this->link->short_code))->getContent());
        $this->assertStringContainsString('r='.$this->link->short_code, $meta['og:url']);
    }

    public function test_language_and_currency_change_the_tags(): void
    {
        $meta = $this->meta((string) $this->page('?r='.$this->link->short_code.'&lang=en&cur=SAR')->assertOk()->getContent());

        $this->assertSame('Steel pot 24', $meta['og:title']);
        $this->assertSame('en_US', $meta['og:locale']);
        $this->assertSame('100.00', $meta['product:price:amount']);
        $this->assertSame('SAR', $meta['product:price:currency']);
        $this->assertStringContainsString('lang=en', $meta['og:url']);
        $this->assertStringContainsString('cur=SAR', $meta['og:url']);
        $this->assertStringContainsString('dir="ltr"', (string) $this->page('?lang=en')->getContent());
    }

    public function test_no_commission_marketer_or_internal_id_in_the_page(): void
    {
        $html = (string) $this->page()->getContent();

        foreach (['777', '5.55', '1.11', 'سلمى', $this->marketer->public_id, $this->product->public_id, $this->product->sku, $this->link->token, 'commission', 'عمولة'] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $html, "page exposes {$secret}");
        }
        $this->assertDoesNotMatchRegularExpression('/"id"\s*:\s*\d+/', $html);
    }

    public function test_short_code_is_shown_with_a_copy_button(): void
    {
        $html = (string) $this->page()->getContent();

        $this->assertStringContainsString('<span class="code-value" id="code-value">'.$this->link->short_code.'</span>', $html);
        $this->assertStringContainsString('id="copy-code"', $html);
    }

    public function test_disabled_link_or_suspended_marketer_shows_the_page_without_the_code(): void
    {
        app(ReferralLinkService::class)->disable($this->link, 'reseller', $this->marketer);
        $html = (string) $this->page()->assertOk()->getContent();
        $this->assertStringNotContainsString($this->link->short_code.'</span>', $html);
        $this->assertSame('قدر ستانلس 24', $this->meta($html)['og:title'], 'no reason is revealed');

        app(ReferralLinkService::class)->enable($this->link->refresh(), 'reseller', $this->marketer);
        ResellerProfile::query()->where('user_id', $this->marketer->id)->update(['status' => 'suspended', 'suspension_reason' => 'x', 'suspended_at' => now()]);
        $this->assertStringNotContainsString('id="copy-code"', (string) $this->page()->getContent());
    }

    public function test_archived_or_unpriced_product_shows_unavailable_with_generic_tags(): void
    {
        $this->product->forceFill(['status' => ProductStatus::Archived])->save();
        $meta = $this->meta((string) $this->page()->assertNotFound()->getContent());
        $this->assertSame('المنتج غير متوفر حالياً', $meta['og:title']);
        $this->assertSame('website', $meta['og:type']);
        $this->assertArrayNotHasKey('product:price:amount', $meta);
        $this->assertStringContainsString('r='.$this->link->short_code, $meta['og:url'], 'the referral code is kept');

        $this->product->forceFill(['status' => ProductStatus::Active])->save();
        $this->page('?cur=USD')->assertNotFound(); // no USD price
        $this->get('/p/does-not-exist')->assertNotFound();
    }

    public function test_english_browser_gets_english_and_unknown_language_gets_arabic(): void
    {
        $this->assertSame('Steel pot 24', $this->meta((string) $this->get('/p/steel-pot-24', ['Accept-Language' => 'en-US,en;q=0.9'])->getContent())['og:title']);
        $this->assertSame('قدر ستانلس 24', $this->meta((string) $this->get('/p/steel-pot-24', ['Accept-Language' => 'fr-FR'])->getContent())['og:title']);
    }

    public function test_html_in_the_description_is_stripped_and_escaped(): void
    {
        ProductTranslation::query()->where('product_id', $this->product->id)->where('locale', 'ar')
            ->update(['name' => 'قدر "مميز" <b>', 'short_description' => '<script>alert(1)</script><img src=x onerror=alert(2)>وصف']);

        $html = (string) $this->page()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('onerror=alert', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('&quot;مميز&quot;', $html);
    }

    public function test_product_without_image_uses_the_store_fallback_image(): void
    {
        ProductImage::query()->delete();
        $meta = $this->meta((string) $this->page()->getContent());

        $this->assertSame('https://souqna.test/images/link-preview-fallback.png', $meta['og:image']);
        $this->assertSame('سوقنا', $meta['og:image:alt']);
        // The file exists, is 1200×630 and is small enough for WhatsApp.
        $file = public_path('images/link-preview-fallback.png');
        [$width, $height] = getimagesize($file) ?: [0, 0];
        $this->assertSame([1200, 630], [$width, $height]);
        $this->assertLessThan(300 * 1024, filesize($file));
    }
}
