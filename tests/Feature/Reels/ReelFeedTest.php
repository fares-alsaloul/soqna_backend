<?php

namespace Tests\Feature\Reels;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PricingService;
use Modules\Reels\Models\Reel;
use Tests\Feature\Commissions\CommissionTestCase;
use Tests\Support\Mp4Fixture;

/** P09b batch 3: the app feed with server prices, views, likes and shares, with no referral effect (BR-194, BR-195, BR-199, D-146, D-147). */
class ReelFeedTest extends CommissionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
    }

    /** @param  list<Product>  $products */
    private function reel(array $products, string $status = 'published', int $sort = 0): string
    {
        $this->actingAsStaff($this->admin);
        $id = $this->post('/api/v1/admin/reels', [
            'video' => new UploadedFile(Mp4Fixture::file(12), 'v.mp4', 'video/mp4', null, true),
            'thumbnail' => UploadedFile::fake()->image('t.jpg', 300, 500),
            'product_ids' => array_map(fn (Product $p) => $p->public_id, $products),
            'sort_order' => $sort,
        ], self::ORIGIN + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        if ($status !== 'draft') {
            $this->patchJson("/api/v1/admin/reels/{$id}", ['status' => 'published'], self::ORIGIN)->assertOk();
        }
        if ($status === 'hidden') {
            $this->patchJson("/api/v1/admin/reels/{$id}", ['status' => 'hidden'], self::ORIGIN)->assertOk();
        }
        $this->app['auth']->forgetGuards();

        return $id;
    }

    private function visitorToken(): string
    {
        return $this->postJson('/api/v1/referrals/visitors')->assertCreated()->json('data.visitor_token');
    }

    /** @return array{int, int} referral clicks and attributions */
    private function referralRows(): array
    {
        return [DB::table('referral_clicks')->count(), DB::table('referral_attributions')->count()];
    }

    public function test_the_feed_shows_published_reels_with_server_prices_in_the_display_currency(): void
    {
        $shown = $this->reel([$this->pan, $this->pot], sort: 1);
        $first = $this->reel([$this->pot]);
        $this->reel([$this->pot], 'draft');
        $this->reel([$this->pot], 'hidden');

        $this->getJson('/api/v1/reels')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first)->assertJsonPath('data.1.id', $shown)
            ->assertJsonPath('data.1.products.0.id', $this->pan->public_id)->assertJsonPath('data.1.products.0.is_primary', true)
            ->assertJsonPath('data.1.products.0.price', ['amount' => '20000', 'currency' => 'YER'])
            ->assertJsonPath('data.1.products.1.price', ['amount' => '10000', 'currency' => 'YER'])
            ->assertJsonPath('data.1.products.1.availability', 'in_stock')
            ->assertJsonPath('data.0.liked', false)
            ->assertJsonMissingPath('data.0.uploaded_by')->assertJsonMissingPath('data.0.status');

        // The customer's currency, or ?currency=, like the catalog (D-28).
        $sar = $this->customer(['preferred_currency' => 'SAR']);
        $this->bearer($sar)->getJson("/api/v1/reels/{$first}")->assertOk()->assertJsonPath('data.products.0.price', ['amount' => '67.00', 'currency' => 'SAR']); // 10000 × 0.0067 (D-164)
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/reels/{$first}?currency=SAR")->assertJsonPath('data.products.0.price.currency', 'SAR');

        // A price change shows at once: the price is never stored on the reel (BR-195).
        $this->actingAs($this->admin);
        app(PricingService::class)->setPrice($this->pot, 'YER', '9500');
        $this->app['auth']->forgetGuards();
        $this->travel(1)->seconds();
        $this->getJson("/api/v1/reels/{$first}?currency=YER")->assertJsonPath('data.products.0.price', ['amount' => '9500', 'currency' => 'YER']);
    }

    public function test_hidden_draft_and_unknown_reels_are_404_and_a_reel_without_an_active_product_disappears(): void
    {
        $hidden = $this->reel([$this->pot], 'hidden');
        $draft = $this->reel([$this->pot], 'draft');
        foreach ([$hidden, $draft, str_repeat('0', 26)] as $id) {
            $this->getJson("/api/v1/reels/{$id}")->assertNotFound();
            $this->postJson("/api/v1/reels/{$id}/views")->assertNotFound();
            $this->postJson("/api/v1/reels/{$id}/shares")->assertNotFound();
        }

        $id = $this->reel([$this->pot]);
        Product::query()->whereKey($this->pot->id)->update(['status' => 'inactive']); // even without the auto-hide event
        $this->getJson("/api/v1/reels/{$id}")->assertNotFound();
        $this->getJson('/api/v1/reels')->assertJsonCount(0, 'data');
    }

    public function test_views_count_once_per_viewer_in_the_window(): void
    {
        $id = $this->reel([$this->pot]);
        $reel = Reel::query()->where('public_id', $id)->firstOrFail();
        $token = $this->visitorToken();

        $this->postJson("/api/v1/reels/{$id}/views")->assertOk()->assertJsonPath('data.counted', false); // no identity
        $this->postJson("/api/v1/reels/{$id}/views", ['visitor_token' => 'unknown'])->assertJsonPath('data.counted', false);
        $this->postJson("/api/v1/reels/{$id}/views", ['visitor_token' => $token])->assertJsonPath('data.counted', true);
        $this->postJson("/api/v1/reels/{$id}/views", ['visitor_token' => $token])->assertJsonPath('data.counted', false);

        $this->bearer($this->customer)->postJson("/api/v1/reels/{$id}/views")->assertJsonPath('data.counted', true);
        $this->bearer($this->customer)->postJson("/api/v1/reels/{$id}/views")->assertJsonPath('data.counted', false);

        $this->travel(31)->minutes(); // reels.view_dedup_minutes = 30
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/reels/{$id}/views", ['visitor_token' => $token])->assertJsonPath('data.counted', true);
        $this->assertSame(3, DB::table('reel_views')->where('reel_id', $reel->id)->count());
    }

    public function test_like_once_per_user_unlike_and_share_counter(): void
    {
        $id = $this->reel([$this->pot]);
        $this->putJson("/api/v1/reels/{$id}/like")->assertUnauthorized();

        $this->bearer($this->customer)->putJson("/api/v1/reels/{$id}/like")->assertOk()->assertJsonPath('data', ['liked' => true, 'likes_count' => 1]);
        $this->bearer($this->customer)->putJson("/api/v1/reels/{$id}/like")->assertOk()->assertJsonPath('data.likes_count', 1);
        $this->bearer($this->marketer)->putJson("/api/v1/reels/{$id}/like")->assertJsonPath('data.likes_count', 2);
        $this->bearer($this->customer)->getJson("/api/v1/reels/{$id}")->assertJsonPath('data.liked', true)->assertJsonPath('data.likes_count', 2);
        $this->bearer($this->customer)->deleteJson("/api/v1/reels/{$id}/like")->assertOk()->assertJsonPath('data', ['liked' => false, 'likes_count' => 1]);
        $this->bearer($this->customer)->deleteJson("/api/v1/reels/{$id}/like")->assertOk()->assertJsonPath('data.likes_count', 1);

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/reels/{$id}/shares")->assertOk()->assertJsonPath('data.share_count', 1);
        $this->postJson("/api/v1/reels/{$id}/shares")->assertJsonPath('data.share_count', 2);
        $this->getJson("/api/v1/reels/{$id}")->assertJsonPath('data.share_count', 2);
    }

    public function test_browsing_reels_never_records_a_referral_click_or_changes_attribution(): void
    {
        // An existing attribution through the marketer's link.
        $this->bearer($this->customer)->postJson('/api/v1/referrals/visits', ['link_code' => $this->links[$this->pot->id]->short_code, 'product_id' => $this->pot->public_id], self::UA)->assertOk();
        $attribution = DB::table('referral_attributions')->orderBy('id')->get()->toArray();
        $before = $this->referralRows();

        $id = $this->reel([$this->pot]);
        $token = $this->visitorToken();
        $this->bearer($this->customer)->getJson('/api/v1/reels', self::UA)->assertOk();
        $this->bearer($this->customer)->getJson("/api/v1/reels/{$id}", self::UA)->assertOk();
        $this->bearer($this->customer)->postJson("/api/v1/reels/{$id}/views", [], self::UA)->assertOk();
        $this->bearer($this->customer)->putJson("/api/v1/reels/{$id}/like", [], self::UA)->assertOk();
        $this->bearer($this->customer)->postJson("/api/v1/reels/{$id}/shares", [], self::UA)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/reels/{$id}/views", ['visitor_token' => $token], self::UA)->assertOk();

        $this->assertSame($before, $this->referralRows());
        $this->assertEquals($attribution, DB::table('referral_attributions')->orderBy('id')->get()->toArray());
    }

    public function test_the_feed_has_no_n_plus_one(): void
    {
        $this->reel([$this->pot]);
        DB::enableQueryLog();
        $this->getJson('/api/v1/reels')->assertOk();
        $one = count(DB::getQueryLog());

        foreach (range(1, 4) as $i) {
            $this->reel([$this->pot, $this->pan], sort: $i);
        }
        DB::flushQueryLog();
        $this->getJson('/api/v1/reels')->assertOk()->assertJsonCount(5, 'data');
        $this->assertSame($one, count(DB::getQueryLog()));
    }
}
