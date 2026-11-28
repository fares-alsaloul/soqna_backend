<?php

namespace Tests\Feature\LinkPreview;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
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

/** P12b batch 3: App Links / Universal Links files, preview cache and its invalidation, the share endpoint. */
class AppLinksAndCacheTest extends AuthTestCase
{
    use CatalogFixtures;

    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private Product $product;

    private ReferralLink $link;

    private User $marketer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['souqna.referrals.share_base_url' => 'https://souqna.test', 'app.url' => 'https://souqna.test']);

        $admin = $this->userWithRoles(['system_admin']);
        $this->product = Product::factory()->create(['slug' => 'steel-pot-24', 'status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر']);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'en', 'name' => 'Pot']);
        $this->actingAs($admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '15000');
        $this->giveStock($this->product);
        app(CommissionRuleService::class)->createVersion($this->product, Type::Percentage, null, '5', [], null, null, $admin);
        $this->app['auth']->forgetGuards();
        $this->travel(1)->seconds();

        $this->marketer = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $this->marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::factory()->create(['user_id' => $this->marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->link = app(ReferralLinkService::class)->linkFor($profile, $this->product);
    }

    private function title(): string
    {
        preg_match('/property="og:title" content="([^"]*)"/', (string) $this->get('/p/steel-pot-24', ['User-Agent' => 'WhatsApp/2', 'Accept-Language' => 'ar'])->getContent(), $m);

        return html_entity_decode($m[1] ?? '', ENT_QUOTES);
    }

    private function price(): string
    {
        preg_match('/property="product:price:amount" content="([^"]*)"/', (string) $this->get('/p/steel-pot-24', ['User-Agent' => 'WhatsApp/2'])->getContent(), $m);

        return $m[1] ?? '';
    }

    public function test_assetlinks_and_aasa_are_json_without_redirect(): void
    {
        config([
            'souqna.app.android_package' => 'ye.souqna.app',
            'souqna.app.android_sha256_fingerprints' => ['AA:BB:CC'],
            'souqna.app.ios_team_id' => 'TEAM123',
            'souqna.app.ios_bundle_id' => 'ye.souqna.app',
        ]);

        $android = $this->get('/.well-known/assetlinks.json')->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertSame('ye.souqna.app', $android->json('0.target.package_name'));
        $this->assertSame(['AA:BB:CC'], $android->json('0.target.sha256_cert_fingerprints'));
        $this->assertSame(['delegate_permission/common.handle_all_urls'], $android->json('0.relation'));

        $ios = $this->get('/.well-known/apple-app-site-association')->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertSame(['TEAM123.ye.souqna.app'], $ios->json('applinks.details.0.appIDs'));
        $this->assertSame([['/' => '/p/*']], $ios->json('applinks.details.0.components'));
        $this->assertStringContainsString('"/p/*"', (string) $ios->getContent(), 'slashes are not escaped');

        // No session cookie on these files.
        $ios->assertCookieMissing(config('session.cookie'));
    }

    public function test_files_are_valid_but_empty_until_identifiers_are_set(): void
    {
        $this->get('/.well-known/assetlinks.json')->assertOk()->assertExactJson([]);
        $this->get('/.well-known/apple-app-site-association')->assertOk()->assertExactJson(['applinks' => ['details' => []]]);
    }

    public function test_preview_is_cached_and_invalidated_by_catalog_changes(): void
    {
        $this->assertSame('قدر', $this->title());

        // A direct database change is not seen while cached…
        DB::table('product_translations')->where('product_id', $this->product->id)->where('locale', 'ar')->update(['name' => 'قدر جديد']);
        $this->assertSame('قدر', $this->title());

        // …but any change through the Catalog services invalidates it at once.
        $this->actingAs($this->userWithRoles(['system_admin']));
        app(PricingService::class)->setPrice($this->product, 'YER', '14000');
        $this->giveStock($this->product);
        $this->app['auth']->forgetGuards();
        $this->assertSame('قدر جديد', $this->title());
        $this->assertSame('14000', $this->price());
    }

    public function test_image_and_product_changes_invalidate_the_preview(): void
    {
        $this->price();

        $this->actingAsStaff($this->userWithRoles(['products_manager']));
        $this->post("/api/v1/admin/products/{$this->product->public_id}/images", ['images' => [UploadedFile::fake()->image('a.jpg', 600, 600)]], self::ORIGIN + ['Accept' => 'application/json'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->assertStringContainsString('_og.jpg', (string) $this->get('/p/steel-pot-24', ['User-Agent' => 'WhatsApp/2'])->getContent());

        $this->actingAsStaff($this->userWithRoles(['products_manager']));
        $this->postJson("/api/v1/admin/products/{$this->product->public_id}/archive", [], self::ORIGIN)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get('/p/steel-pot-24', ['User-Agent' => 'WhatsApp/2'])->assertNotFound();
    }

    public function test_share_endpoint_gives_the_link_text_and_preview_to_the_owner_only(): void
    {
        $this->bearer($this->marketer)->getJson("/api/v1/referrals/links/{$this->link->public_id}/share", ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.short_code', $this->link->short_code)
            ->assertJsonPath('data.url', 'https://souqna.test/p/steel-pot-24?r='.$this->link->short_code)
            ->assertJsonPath('data.share_text', fn (string $t) => str_contains($t, $this->link->short_code))
            ->assertJsonPath('data.preview.title', 'Pot')
            ->assertJsonPath('data.preview.price', ['amount' => '15000', 'currency' => 'YER'])
            ->assertJsonPath('data.preview.image_url', 'https://souqna.test/images/link-preview-fallback.png');

        $other = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $other->id, 'status' => ResellerApplicationStatus::Approved]);
        ResellerProfile::factory()->create(['user_id' => $other->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->app['auth']->forgetGuards();
        $this->bearer($other)->getJson("/api/v1/referrals/links/{$this->link->public_id}/share")->assertNotFound();
    }
}
