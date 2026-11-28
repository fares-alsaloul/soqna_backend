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
use Modules\Reels\Jobs\ProcessReelVideo;
use Modules\Reels\Models\Reel;
use Modules\Reels\Support\Mp4Inspector;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\Mp4Fixture;

/** P09b batch 1: upload by staff with reels.manage only, MP4 checks, limits from settings, products (D-73, D-143 to D-146, D-149). */
class ReelUploadTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private Product $active;

    private Product $draft;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
        $this->active = Product::factory()->create(['status' => ProductStatus::Active]);
        $this->draft = Product::factory()->create(['status' => ProductStatus::Draft]);
    }

    private function video(int $seconds = 20, int $pad = 0, string $name = 'clip.mp4'): UploadedFile
    {
        return new UploadedFile(Mp4Fixture::file($seconds, $pad), $name, 'video/mp4', null, true);
    }

    /** @param  array<string, mixed>  $overrides */
    private function upload(User $staff, array $overrides = []): TestResponse
    {
        $this->actingAsStaff($staff);

        return $this->post('/api/v1/admin/reels', array_merge([
            'video' => $this->video(),
            'thumbnail' => UploadedFile::fake()->image('t.jpg', 400, 700),
            'product_ids' => [$this->active->public_id, $this->draft->public_id],
        ], $overrides), self::ORIGIN + ['Accept' => 'application/json']);
    }

    public function test_staff_with_reels_manage_uploads_a_draft_linked_to_products(): void
    {
        $staff = $this->userWithRoles(['products_manager']);
        $response = $this->upload($staff, ['primary_product_id' => $this->draft->public_id, 'sort_order' => 5])->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.duration_seconds', 20)
            ->assertJsonPath('data.sort_order', 5)->assertJsonPath('data.share_count', 0)
            ->assertJsonPath('data.views_count', 0)->assertJsonPath('data.likes_count', 0)
            ->assertJsonCount(2, 'data.products')
            ->assertJsonPath('data.products.0.id', $this->draft->public_id)->assertJsonPath('data.products.0.is_primary', true)
            ->assertJsonPath('data.products.1.is_primary', false);

        $reel = Reel::query()->where('public_id', $response->json('data.id'))->firstOrFail();
        Storage::disk('public')->assertExists([$reel->video_path, (string) $reel->thumbnail_path]);
        $this->assertStringStartsWith('reels/videos/', $reel->video_path);
        $this->assertSame(1, DB::table('reel_products')->where('reel_id', $reel->id)->where('is_primary', true)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'reels.uploaded', 'actor_id' => $staff->id]);
        Queue::assertPushed(ProcessReelVideo::class, fn (ProcessReelVideo $job): bool => $job->reelId === $reel->id);

        // Without primary_product_id the first product is primary.
        $this->upload($staff)->assertCreated()->assertJsonPath('data.products.0.id', $this->active->public_id)->assertJsonPath('data.products.0.is_primary', true);
    }

    public function test_only_reels_manage_uploads(): void
    {
        foreach (['customer_service', 'finance_staff', 'orders_officer'] as $role) {
            $this->upload($this->userWithRoles([$role]))->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $marketer = $this->userWithRoles(['customer', 'reseller']);
        $this->bearer($marketer)->post('/api/v1/admin/reels', ['product_ids' => [$this->active->public_id]], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame(0, Reel::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_type_size_duration_and_products_are_checked_with_translated_messages(): void
    {
        $staff = $this->userWithRoles(['store_admin']);

        // Not an MP4 by its bytes, whatever the name.
        $fake = UploadedFile::fake()->createWithContent('clip.mp4', "%PDF-1.4\n%fake\n");
        $this->upload($staff, ['video' => $fake])->assertUnprocessable()->assertJsonPath('errors.video.0', __('reels.video_type', [], 'en'));

        // Longer than reels.max_duration_seconds (60), in Arabic.
        $this->actingAsStaff($staff);
        $this->post('/api/v1/admin/reels', [
            'video' => $this->video(61), 'thumbnail' => UploadedFile::fake()->image('t.jpg', 400, 700), 'product_ids' => [$this->active->public_id],
        ], self::ORIGIN + ['Accept' => 'application/json', 'Accept-Language' => 'ar'])
            ->assertUnprocessable()->assertJsonPath('errors.video.0', 'مدة المقطع أطول من الحد المسموح (60 ثانية).');

        // Larger than reels.max_size_mb (lowered to 1 for the test).
        DB::table('store_settings')->where('setting_key', 'reels.max_size_mb')->update(['value' => json_encode(1)]);
        $this->upload($staff, ['video' => $this->video(10, 1024 * 1024 + 1)])->assertUnprocessable()
            ->assertJsonPath('errors.video.0', __('reels.video_too_large', ['max' => 1], 'en'));

        // A broken MP4 (no moov box).
        $broken = new UploadedFile(Mp4Fixture::file(5), 'b.mp4', 'video/mp4', null, true);
        file_put_contents($broken->getRealPath(), substr((string) file_get_contents($broken->getRealPath()), 0, 40));
        $this->upload($staff, ['video' => $broken])->assertUnprocessable()->assertJsonValidationErrors('video');

        $this->upload($staff, ['thumbnail' => UploadedFile::fake()->create('t.gif', 10, 'image/gif')])->assertUnprocessable()->assertJsonValidationErrors('thumbnail');
        $this->upload($staff, ['product_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('product_ids');
        $this->upload($staff, ['product_ids' => [$this->active->public_id, $this->active->public_id]])->assertUnprocessable()->assertJsonValidationErrors('product_ids.0');
        $this->upload($staff, ['primary_product_id' => $this->draft->public_id, 'product_ids' => [$this->active->public_id]])->assertUnprocessable()->assertJsonValidationErrors('primary_product_id');

        $archived = Product::factory()->create(['status' => ProductStatus::Archived]);
        $this->upload($staff, ['product_ids' => [$archived->public_id]])->assertUnprocessable()->assertJsonValidationErrors('product_ids');
        $this->upload($staff, ['product_ids' => [str_repeat('0', 26)]])->assertUnprocessable()->assertJsonValidationErrors('product_ids');

        $this->assertSame(0, Reel::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles(), 'nothing stored after a rejected upload');
    }

    public function test_the_mp4_reader_handles_both_mvhd_versions_and_rejects_other_files(): void
    {
        $this->assertSame(42, Mp4Inspector::durationSeconds(Mp4Fixture::file(42)));
        $this->assertSame(61, Mp4Inspector::durationSeconds(Mp4Fixture::file(61, 0, 1)));
        $text = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($text, str_repeat('not a video ', 20));
        $this->assertNull(Mp4Inspector::durationSeconds($text));
        $this->assertNull(Mp4Inspector::durationSeconds($text.'-missing'));
    }

    public function test_no_comments_route_exists(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn (string $u) => str_contains($u, 'reels'));
        $this->assertNotEmpty($routes);
        $this->assertEmpty($routes->filter(fn (string $u) => str_contains($u, 'comment')));
    }
}
