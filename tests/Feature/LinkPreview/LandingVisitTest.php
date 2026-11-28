<?php

namespace Tests\Feature\LinkPreview;

use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\LinkPreview\LinkPreviewController;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Referrals\Models\ReferralClick;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\CommissionRuleService;
use Modules\Referrals\Services\ReferralLinkService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Settings\Models\StoreSetting;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\CatalogFixtures;

/** P12b batch 2: crawlers get tags only; a person served the page is a qualifying visit; store links (D-12, D-13). */
class LandingVisitTest extends AuthTestCase
{
    use CatalogFixtures;

    private const BROWSER = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36', 'Accept-Language' => 'ar'];

    private ReferralLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['souqna.referrals.share_base_url' => 'https://souqna.test', 'souqna.app.android_package' => 'ye.souqna.app', 'souqna.app.app_store_url' => 'https://apps.apple.com/app/id000']);

        $admin = $this->userWithRoles(['system_admin']);
        $product = Product::factory()->create(['slug' => 'steel-pot-24', 'status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $product->id, 'locale' => 'ar', 'name' => 'قدر']);
        $this->actingAs($admin);
        app(PricingService::class)->setPrice($product, 'YER', '15000');
        $this->giveStock($product);
        app(CommissionRuleService::class)->createVersion($product, Type::Percentage, null, '5', [], null, null, $admin);
        $this->app['auth']->forgetGuards();
        $this->travel(1)->seconds();

        $marketer = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::factory()->create(['user_id' => $marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->link = app(ReferralLinkService::class)->linkFor($profile, $product);
    }

    private function open(array $headers = self::BROWSER): TestResponse
    {
        return $this->get('/p/steel-pot-24?r='.$this->link->short_code.'&utm_source=whatsapp', $headers)->assertOk();
    }

    /** @return array<string, string> */
    private function ua(string $agent): array
    {
        return ['User-Agent' => $agent, 'Accept-Language' => 'ar'];
    }

    public function test_preview_fetchers_get_tags_but_no_click_or_attribution(): void
    {
        foreach ([
            'WhatsApp/2.23.20.0 A',
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
            'TelegramBot (like TwitterBot)',
            'Twitterbot/1.0',
            '',
        ] as $agent) {
            $html = (string) $this->open($this->ua($agent))->getContent();
            $this->assertStringContainsString('og:title', $html);
        }

        $this->assertSame(0, ReferralClick::query()->count());
        $this->assertSame(0, ReferralAttribution::query()->count());
    }

    public function test_crawler_list_is_an_editable_setting(): void
    {
        StoreSetting::query()->whereKey('referrals.crawler_user_agents')->update(['value' => json_encode(['MyPreviewBot'])]);

        $this->open($this->ua('MyPreviewBot/2.0'));
        $this->assertSame(0, ReferralClick::query()->count());
    }

    public function test_a_person_creates_one_qualifying_click_and_a_visitor_cookie(): void
    {
        $response = $this->open();

        $response->assertCookie(LinkPreviewController::VISITOR_COOKIE);
        $this->assertSame(1, ReferralClick::query()->where('is_qualified', true)->count());
        $this->assertSame('web_landing', ReferralClick::query()->value('source_platform'));
        $this->assertSame('whatsapp', ReferralClick::query()->value('utm_source'));
        $this->assertSame($this->link->id, ReferralAttribution::query()->value('referral_link_id'));

        // Same browser again within the window: logged as a duplicate, not counted twice.
        $cookie = $response->getCookie(LinkPreviewController::VISITOR_COOKIE, false)?->getValue();
        $this->withUnencryptedCookie(LinkPreviewController::VISITOR_COOKIE, (string) $cookie);
        $this->open()->assertCookieMissing(LinkPreviewController::VISITOR_COOKIE);

        $this->assertSame(1, ReferralClick::query()->where('is_qualified', true)->count());
        $this->assertSame(1, ReferralClick::query()->where('is_duplicate', true)->count());
        $this->assertSame(1, $this->link->refresh()->clicks_count);
        $this->assertSame(1, ReferralAttribution::query()->count());
    }

    public function test_no_code_means_no_click(): void
    {
        $this->get('/p/steel-pot-24', self::BROWSER)->assertOk();
        $this->assertSame(0, ReferralClick::query()->count());
    }

    public function test_play_link_carries_the_code_in_the_install_referrer(): void
    {
        $html = (string) $this->open()->getContent();

        preg_match('/id="store-play" href="([^"]+)"/', $html, $m);
        $url = html_entity_decode($m[1] ?? '', ENT_QUOTES);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://play.google.com/store/apps/details?', $url);
        $this->assertSame('ye.souqna.app', $query['id']);
        parse_str($query['referrer'], $referrer);
        $this->assertSame($this->link->short_code, $referrer['r']);

        // The same string is what the app forwards to the install-referrer endpoint.
        $this->postJson('/api/v1/referrals/install-referrer', ['referrer' => $query['referrer']], ['User-Agent' => 'Dart/3.14'])
            ->assertOk()->assertJsonPath('data.product_slug', 'steel-pot-24');

        $this->assertStringContainsString('id="store-ios" href="https://apps.apple.com/app/id000"', $html);
    }

    public function test_store_buttons_are_hidden_until_the_identifiers_are_set(): void
    {
        config(['souqna.app.android_package' => '', 'souqna.app.app_store_url' => '']);
        $html = (string) $this->open()->getContent();

        $this->assertStringNotContainsString('id="store-play"', $html);
        $this->assertStringNotContainsString('id="store-ios"', $html);
    }

    public function test_disabled_link_is_logged_but_does_not_qualify(): void
    {
        // A disabled link: the person still sees the page; the click is logged but does not qualify (D-55).
        $this->link->forceFill(['status' => 'disabled', 'disabled_by_type' => 'reseller', 'disabled_at' => now()])->save();
        $this->open();

        $this->assertSame(1, ReferralClick::query()->count());
        $this->assertSame(0, ReferralClick::query()->where('is_qualified', true)->count());
        $this->assertSame(0, ReferralAttribution::query()->count());
    }
}
