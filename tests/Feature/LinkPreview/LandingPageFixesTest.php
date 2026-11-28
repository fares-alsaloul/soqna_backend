<?php

namespace Tests\Feature\LinkPreview;

use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Catalog\Support\ProductCacheVersion;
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

/** P12b batch 4: issues found while checking the page in a mobile browser. */
class LandingPageFixesTest extends AuthTestCase
{
    use CatalogFixtures;

    private const HEADERS = ['User-Agent' => 'WhatsApp/2', 'Accept-Language' => 'ar'];

    private Product $product;

    private ReferralLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $admin = $this->userWithRoles(['system_admin']);
        $this->product = Product::factory()->create(['slug' => 'steel-pot-24', 'status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر']);
        $this->actingAs($admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '15000');
        $this->giveStock($this->product);
        app(CommissionRuleService::class)->createVersion($this->product, Type::Percentage, null, '5', [], null, null, $admin);
        $this->app['auth']->forgetGuards();
        $this->travel(1)->seconds();

        $marketer = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::factory()->create(['user_id' => $marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->link = app(ReferralLinkService::class)->linkFor($profile, $this->product);
    }

    public function test_unknown_slug_does_not_show_another_products_code(): void
    {
        $html = (string) $this->get('/p/no-such-product?r='.$this->link->short_code, self::HEADERS)->assertNotFound()->getContent();

        $this->assertStringNotContainsString('id="copy-code"', $html);
    }

    public function test_archived_product_of_the_link_keeps_its_code(): void
    {
        $this->product->forceFill(['status' => ProductStatus::Archived])->save();
        $html = (string) $this->get('/p/steel-pot-24?r='.$this->link->short_code, self::HEADERS)->assertNotFound()->getContent();

        $this->assertStringContainsString('id="copy-code"', $html);
    }

    public function test_image_type_matches_the_file(): void
    {
        $this->assertStringContainsString('og:image:type" content="image/png"', (string) $this->get('/p/steel-pot-24', self::HEADERS)->getContent());

        ProductImage::factory()->create(['product_id' => $this->product->id, 'path' => 'products/x/a.webp', 'is_primary' => true]);
        ProductCacheVersion::bump($this->product->id);
        $this->assertStringContainsString('og:image:type" content="image/jpeg"', (string) $this->get('/p/steel-pot-24', self::HEADERS)->getContent());
    }

    public function test_image_scales_with_the_screen(): void
    {
        $this->assertStringContainsString('width: 100%; height: auto;', (string) $this->get('/p/steel-pot-24', self::HEADERS)->getContent());
    }
}
