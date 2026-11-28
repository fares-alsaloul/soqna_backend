<?php

namespace Tests\Feature\Promotions;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Promotions\Models\PromoAd;
use Tests\Feature\Auth\AuthTestCase;

/** Promo ads (D-162): admin management, images, links, and the public feed by date and audience. */
class PromoAdTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000', 'Accept' => 'application/json'];

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->staff = $this->userWithRoles(['store_admin']);
    }

    /** @param  array<string, mixed>  $fields */
    private function create(array $fields = []): TestResponse
    {
        $this->actingAsStaff($this->staff);

        return $this->post('/api/v1/admin/promo-ads', [
            'name' => 'عرض الأسبوع',
            'image' => UploadedFile::fake()->image('ad.jpg', 1080, 1350),
            'starts_at' => now()->subHour()->toIso8601String(),
            'ends_at' => now()->addDays(3)->toIso8601String(),
            ...$fields,
        ], self::ORIGIN);
    }

    public function test_staff_create_an_ad_and_images_are_stored_as_two_webp_sizes(): void
    {
        $res = $this->create([
            'image_en' => UploadedFile::fake()->image('ad-en.png', 1600, 900),
            'audience' => 'guests',
            'frequency' => 'every_n_days',
            'frequency_days' => 3,
            'auto_close_seconds' => 8,
            'priority' => 5,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.audience', 'guests')
            ->assertJsonPath('data.frequency_days', 3)
            ->assertJsonPath('data.auto_close_seconds', 8);

        $ad = PromoAd::query()->where('public_id', $res->json('data.id'))->firstOrFail();
        foreach ([$ad->image_path, $ad->image_small_path, $ad->image_en_path, $ad->image_en_small_path] as $path) {
            Storage::disk('public')->assertExists((string) $path);
            $this->assertStringEndsWith('.webp', (string) $path);
        }
        // Large is capped at 1440 px; the English image keeps its own (landscape) shape.
        $this->assertSame(1080, $ad->image_width);
        $this->assertSame(1440, $ad->image_en_width);
        $this->assertSame(810, $ad->image_en_height);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'promo_ads.created')->exists());
    }

    public function test_validation_dates_links_and_files(): void
    {
        $this->create(['ends_at' => now()->subDay()->toIso8601String()])->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->create(['link_type' => 'url', 'link_value' => 'http://example.com'])->assertStatus(422)->assertJsonValidationErrors('link_value');
        $this->create(['link_type' => 'path', 'link_value' => '/checkout'])->assertStatus(422)->assertJsonValidationErrors('link_value');
        $this->create(['link_type' => 'product', 'link_value' => str_repeat('A', 26)])->assertStatus(422)->assertJsonValidationErrors('link_value');
        $this->create(['frequency' => 'every_n_days'])->assertStatus(422)->assertJsonValidationErrors('frequency_days');
        $this->create(['image' => UploadedFile::fake()->image('tiny.jpg', 100, 100)])->assertStatus(422)->assertJsonValidationErrors('image');
        $this->create(['image' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422)->assertJsonValidationErrors('image');
        $this->assertSame(0, PromoAd::query()->count());
    }

    public function test_update_replace_image_and_delete(): void
    {
        $id = $this->create(['image_en' => UploadedFile::fake()->image('en.jpg', 800, 800)])->assertCreated()->json('data.id');
        $ad = PromoAd::query()->where('public_id', $id)->firstOrFail();
        $oldAr = $ad->image_path;
        $oldEn = (string) $ad->image_en_path;

        $this->actingAsStaff($this->staff);
        $this->patchJson("/api/v1/admin/promo-ads/{$id}", ['is_active' => false, 'remove_image_en' => true], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.status', 'disabled')->assertJsonPath('data.image_en', null);
        Storage::disk('public')->assertMissing($oldEn);

        $this->patchJson("/api/v1/admin/promo-ads/{$id}", ['ends_at' => now()->subYear()->toIso8601String()], self::ORIGIN)
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->patchJson("/api/v1/admin/promo-ads/{$id}", ['image' => 'x'], self::ORIGIN)->assertStatus(422);

        $this->post("/api/v1/admin/promo-ads/{$id}/image", ['lang' => 'ar', 'image' => UploadedFile::fake()->image('new.jpg', 900, 900)], self::ORIGIN)->assertOk();
        Storage::disk('public')->assertMissing($oldAr);

        $paths = [$ad->fresh()?->image_path, $ad->fresh()?->image_small_path];
        $this->deleteJson("/api/v1/admin/promo-ads/{$id}", [], self::ORIGIN)->assertOk();
        $this->assertNull(PromoAd::query()->find($ad->id));
        foreach ($paths as $path) {
            Storage::disk('public')->assertMissing((string) $path);
        }
        $this->getJson("/api/v1/admin/promo-ads/{$id}", self::ORIGIN)->assertNotFound();
    }

    public function test_the_admin_list_filters_by_status(): void
    {
        PromoAd::factory()->create(['name' => 'live']);
        PromoAd::factory()->create(['name' => 'later', 'starts_at' => now()->addDay()]);
        PromoAd::factory()->create(['name' => 'old', 'starts_at' => now()->subWeek(), 'ends_at' => now()->subDay()]);
        PromoAd::factory()->create(['name' => 'off', 'is_active' => false]);

        $this->actingAsStaff($this->staff);
        foreach (['active' => 'live', 'scheduled' => 'later', 'expired' => 'old', 'disabled' => 'off'] as $status => $name) {
            $this->getJson("/api/v1/admin/promo-ads?status={$status}", self::ORIGIN)
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', $name)->assertJsonPath('data.0.status', $status);
        }
    }

    public function test_the_public_feed_shows_live_ads_for_the_audience_by_priority(): void
    {
        PromoAd::factory()->create(['name' => 'low', 'priority' => 1]);
        $top = PromoAd::factory()->create(['name' => 'top', 'priority' => 9]);
        $guests = PromoAd::factory()->create(['audience' => 'guests']);
        $members = PromoAd::factory()->create(['audience' => 'signed_in']);
        PromoAd::factory()->create(['starts_at' => now()->addDay()]);
        PromoAd::factory()->create(['ends_at' => now()->subMinute()]);
        PromoAd::factory()->create(['is_active' => false]);

        $guestIds = $this->getJson('/api/v1/promo-ads')->assertOk()->json('data.*.id');
        $this->assertSame($top->public_id, $guestIds[0]);
        $this->assertContains($guests->public_id, $guestIds);
        $this->assertNotContains($members->public_id, $guestIds);
        $this->assertCount(3, $guestIds);

        $memberIds = $this->bearer($this->customer())->getJson('/api/v1/promo-ads')->assertOk()->json('data.*.id');
        $this->assertContains($members->public_id, $memberIds);
        $this->assertNotContains($guests->public_id, $memberIds);
    }

    /** D-168: banners and popups are kept apart; the slider gets its interval from the settings. */
    public function test_banners_have_their_own_feed_with_the_interval(): void
    {
        $popup = PromoAd::factory()->create(['priority' => 5]);
        $banner = $this->create(['placement' => 'banner', 'priority' => 3])->assertCreated()
            ->assertJsonPath('data.placement', 'banner')->json('data.id');
        $second = PromoAd::factory()->create(['placement' => 'banner', 'priority' => 9]);
        $this->app['auth']->forgetGuards();

        $this->assertSame([$popup->public_id], $this->getJson('/api/v1/promo-ads')->assertOk()->json('data.*.id'));

        $res = $this->getJson('/api/v1/promo-banners')->assertOk()->assertJsonPath('data.interval_seconds', 5);
        $this->assertSame([$second->public_id, $banner], $res->json('data.items.*.id'));
        $this->assertArrayNotHasKey('frequency', $res->json('data.items.0'));

        DB::table('store_settings')->updateOrInsert(['setting_key' => 'promotions.banner_interval_seconds'], ['value' => '8']);
        $this->getJson('/api/v1/promo-banners')->assertJsonPath('data.interval_seconds', 8);

        $this->actingAsStaff($this->staff);
        $this->getJson('/api/v1/admin/promo-ads?placement=banner', self::ORIGIN)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_the_feed_picks_the_image_language_and_resolves_links_now(): void
    {
        $product = Product::factory()->create(['status' => ProductStatus::Active]);
        $ad = PromoAd::factory()->create([
            'link_type' => 'product',
            'link_value' => $product->public_id,
            'image_en_path' => 'promo/x/en.webp',
            'image_en_small_path' => 'promo/x/en_small.webp',
            'image_en_width' => 1600,
            'image_en_height' => 900,
            'auto_close_seconds' => 6,
        ]);

        $ar = $this->getJson('/api/v1/promo-ads', ['Accept-Language' => 'ar'])->assertOk();
        $ar->assertJsonPath('data.0.link.type', 'product')->assertJsonPath('data.0.link.product_slug', $product->slug)
            ->assertJsonPath('data.0.auto_close_seconds', 6)->assertJsonPath('data.0.image.width', 1080);
        $this->assertStringEndsWith($ad->image_path, (string) $ar->json('data.0.image.url'));

        $en = $this->getJson('/api/v1/promo-ads', ['Accept-Language' => 'en'])->assertOk();
        $this->assertStringEndsWith('promo/x/en.webp', (string) $en->json('data.0.image.url'));
        $en->assertJsonPath('data.0.image.width', 1600);

        // The product went inactive after the ad was made: the ad stays, the link is dropped.
        $product->forceFill(['status' => ProductStatus::Inactive])->save();
        $this->getJson('/api/v1/promo-ads')->assertJsonPath('data.0.link.type', 'none');
    }

    public function test_the_feed_has_no_price_or_discount_fields(): void
    {
        PromoAd::factory()->create();
        $keys = array_keys((array) $this->getJson('/api/v1/promo-ads')->json('data.0'));
        sort($keys);
        $this->assertSame(['auto_close_seconds', 'ends_at', 'frequency', 'frequency_days', 'id', 'image', 'link'], $keys);
    }
}
