<?php

namespace Tests\Feature\Reels;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PricingService;
use Modules\Catalog\Services\ProductService;
use Modules\Reels\Models\Reel;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\Mp4Fixture;

/** P09b batch 2: state machine, admin list and counters, auto-hide when no active product is left (D-148, D-150, §12). */
class ReelAdminTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $staff;

    private Product $active;

    private Product $other;

    private Product $draft;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
        $this->staff = $this->userWithRoles(['store_admin']);
        $this->active = Product::factory()->create(['status' => ProductStatus::Active]);
        $this->other = Product::factory()->create(['status' => ProductStatus::Active]);
        $this->draft = Product::factory()->create(['status' => ProductStatus::Draft]);
    }

    /** @param  list<Product>  $products */
    private function upload(array $products, int $sort = 0): string
    {
        $this->actingAsStaff($this->staff);

        return $this->post('/api/v1/admin/reels', [
            'video' => new UploadedFile(Mp4Fixture::file(15), 'v.mp4', 'video/mp4', null, true),
            'thumbnail' => UploadedFile::fake()->image('t.jpg', 300, 500),
            'product_ids' => array_map(fn (Product $p) => $p->public_id, $products),
            'sort_order' => $sort,
        ], self::ORIGIN + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    /** @param  array<string, mixed>  $body */
    private function change(string $id, array $body): TestResponse
    {
        $this->actingAsStaff($this->staff);

        return $this->patchJson("/api/v1/admin/reels/{$id}", $body, self::ORIGIN);
    }

    public function test_the_state_machine(): void
    {
        $onlyDraft = $this->upload([$this->draft]);
        $this->change($onlyDraft, ['status' => 'published'])->assertStatus(409)->assertJsonPath('code', 'CONFLICT_STATE'); // BR-194
        $this->change($onlyDraft, ['status' => 'hidden'])->assertStatus(409); // draft → hidden not allowed

        $id = $this->upload([$this->draft, $this->active]);
        $this->travel(1)->minutes();
        $this->change($id, ['status' => 'published'])->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.published_at', now()->toIso8601String());
        $this->assertDatabaseHas('audit_logs', ['action' => 'reels.published', 'actor_id' => $this->staff->id]);
        $this->change($id, ['status' => 'archived'])->assertStatus(409); // published must be hidden first
        $this->change($id, ['status' => 'hidden'])->assertOk()->assertJsonPath('data.status', 'hidden');
        $this->change($id, ['status' => 'published'])->assertOk(); // re-publish
        $this->change($id, ['status' => 'hidden'])->assertOk();

        DB::table('reel_views')->insert(['reel_id' => Reel::query()->where('public_id', $id)->value('id'), 'viewed_at' => now()]);
        $this->change($id, ['status' => 'archived'])->assertOk()->assertJsonPath('data.status', 'archived')->assertJsonPath('data.views_count', 1); // counters kept
        $this->change($id, ['sort_order' => 3])->assertStatus(409);
        $this->change($id, ['status' => 'published'])->assertStatus(409);
        $this->change($onlyDraft, ['status' => 'archived'])->assertOk();
        $this->change($onlyDraft, ['status' => 'draft'])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_products_order_and_primary_can_change_but_a_published_reel_keeps_an_active_product(): void
    {
        $id = $this->upload([$this->active, $this->draft]);
        $this->change($id, ['status' => 'published'])->assertOk();

        $this->change($id, ['product_ids' => [$this->draft->public_id]])->assertStatus(409); // would leave no active product
        $this->change($id, ['primary_product_id' => $this->draft->public_id])->assertOk()
            ->assertJsonPath('data.products.0.id', $this->draft->public_id)->assertJsonPath('data.products.0.is_primary', true);
        $this->change($id, ['primary_product_id' => $this->other->public_id])->assertUnprocessable()->assertJsonValidationErrors('primary_product_id');
        $this->change($id, ['product_ids' => [$this->other->public_id, $this->active->public_id], 'primary_product_id' => $this->active->public_id, 'sort_order' => 7])->assertOk()
            ->assertJsonCount(2, 'data.products')->assertJsonPath('data.products.0.id', $this->active->public_id)->assertJsonPath('data.sort_order', 7);
        $this->assertSame(1, DB::table('reel_products')->where('is_primary', true)->where('reel_id', Reel::query()->where('public_id', $id)->value('id'))->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'reels.updated', 'actor_id' => $this->staff->id]);
    }

    public function test_the_list_orders_filters_and_counts(): void
    {
        $late = $this->upload([$this->active], 2);
        $first = $this->upload([$this->other], 1);
        $this->change($first, ['status' => 'published'])->assertOk();
        $firstId = Reel::query()->where('public_id', $first)->value('id');
        DB::table('reel_views')->insert([['reel_id' => $firstId, 'viewed_at' => now()], ['reel_id' => $firstId, 'viewed_at' => now()]]);
        DB::table('reel_likes')->insert(['reel_id' => $firstId, 'user_id' => $this->customer()->id, 'created_at' => now()]);

        $this->actingAsStaff($this->staff);
        $this->getJson('/api/v1/admin/reels', self::ORIGIN)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first)->assertJsonPath('data.0.views_count', 2)->assertJsonPath('data.0.likes_count', 1)
            ->assertJsonPath('data.1.id', $late);
        $this->getJson('/api/v1/admin/reels?status=draft', self::ORIGIN)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $late);
        $this->getJson('/api/v1/admin/reels?product_id='.$this->other->public_id, self::ORIGIN)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first);
        $this->getJson("/api/v1/admin/reels/{$first}", self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'published');
        $this->getJson('/api/v1/admin/reels/'.str_repeat('0', 26), self::ORIGIN)->assertNotFound();

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->getJson('/api/v1/admin/reels', self::ORIGIN)->assertForbidden();
        $this->patchJson("/api/v1/admin/reels/{$first}", ['status' => 'hidden'], self::ORIGIN)->assertForbidden();
    }

    public function test_a_published_reel_is_hidden_when_its_last_active_product_leaves_active(): void
    {
        $both = $this->upload([$this->active, $this->other]);
        $single = $this->upload([$this->active]);
        $this->change($both, ['status' => 'published'])->assertOk();
        $this->change($single, ['status' => 'published'])->assertOk();

        $this->actingAs($this->staff);
        app(ProductService::class)->update($this->active->refresh(), ['status' => 'inactive'], null);

        $this->assertSame('hidden', Reel::query()->where('public_id', $single)->firstOrFail()->status->value);
        $this->assertSame('published', Reel::query()->where('public_id', $both)->firstOrFail()->status->value, 'another active product remains');
        $this->assertDatabaseHas('audit_logs', ['action' => 'reels.auto_hidden']);

        // Archiving the other product hides the second reel too; re-activating does not re-publish.
        app(ProductService::class)->archive($this->other->refresh());
        $this->assertSame('hidden', Reel::query()->where('public_id', $both)->firstOrFail()->status->value);
        app(PricingService::class)->setPrice($this->active, 'YER', '1000');
        app(ProductService::class)->update($this->active->refresh(), ['status' => 'active'], null);
        $this->assertSame('hidden', Reel::query()->where('public_id', $single)->firstOrFail()->status->value, 'no automatic re-publish');
    }
}
