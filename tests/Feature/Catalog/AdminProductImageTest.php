<?php

namespace Tests\Feature\Catalog;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Jobs\GenerateProductImageVariants;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Services\ProductImageService;
use Tests\Feature\Auth\AuthTestCase;

/** P09 batch 3: product images, variants on the queue, one primary image. */
class AdminProductImageTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->product = Product::factory()->create();
        $this->actingAsStaff($this->userWithRoles(['products_manager']));
    }

    private function url(string $suffix = ''): string
    {
        return "/api/v1/admin/products/{$this->product->public_id}/images{$suffix}";
    }

    /** @param  list<UploadedFile>  $files */
    private function upload(array $files): TestResponse
    {
        return $this->post($this->url(), ['images' => $files], self::ORIGIN + ['Accept' => 'application/json']);
    }

    public function test_upload_stores_images_and_generates_variants_on_the_queue(): void
    {
        $this->upload([UploadedFile::fake()->image('a.jpg', 1600, 1200), UploadedFile::fake()->image('b.png', 800, 800)])
            ->assertCreated()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.is_primary', true)
            ->assertJsonPath('data.1.is_primary', false);

        // The test queue is sync, so variants exist already.
        $image = ProductImage::query()->orderBy('id')->firstOrFail();
        Storage::disk('public')->assertExists($image->path);
        foreach (ProductImageService::variantPaths($image->path) as $path) {
            Storage::disk('public')->assertExists($path);
        }

        [$w, $h] = getimagesizefromstring((string) Storage::disk('public')->get(ProductImageService::variantPaths($image->path)['og']));
        $this->assertSame([1200, 630], [$w, $h]);
    }

    public function test_variants_job_is_queued(): void
    {
        Queue::fake();

        $this->upload([UploadedFile::fake()->image('a.jpg', 600, 600)])->assertCreated();

        Queue::assertPushed(GenerateProductImageVariants::class, 1);
    }

    public function test_non_image_files_are_rejected(): void
    {
        // Text content with an image extension: rejected on content, not name.
        $fake = UploadedFile::fake()->createWithContent('photo.jpg', 'not an image at all');

        $this->upload([$fake])->assertUnprocessable()->assertJsonValidationErrors('images.0', 'errors');
        $this->upload([UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf')])->assertUnprocessable();
        $this->assertSame(0, ProductImage::query()->count());
    }

    public function test_size_dimension_and_count_limits(): void
    {
        $this->upload([UploadedFile::fake()->image('big.jpg', 600, 600)->size(6000)])->assertUnprocessable();
        $this->upload([UploadedFile::fake()->image('tiny.jpg', 100, 100)])->assertUnprocessable();

        config(['souqna.catalog.images.max_per_product' => 2]);
        $this->upload([UploadedFile::fake()->image('1.jpg', 400, 400), UploadedFile::fake()->image('2.jpg', 400, 400)])->assertCreated();
        $this->upload([UploadedFile::fake()->image('3.jpg', 400, 400)])->assertUnprocessable();
    }

    public function test_only_one_primary_image(): void
    {
        $this->upload([UploadedFile::fake()->image('a.jpg', 400, 400), UploadedFile::fake()->image('b.jpg', 400, 400)])->assertCreated();
        $second = ProductImage::query()->orderByDesc('id')->firstOrFail();

        $this->patchJson($this->url("/{$second->id}"), ['is_primary' => true], self::ORIGIN)->assertOk();

        $this->assertSame(1, ProductImage::query()->where('product_id', $this->product->id)->where('is_primary', true)->count());
        $this->assertTrue($second->refresh()->is_primary);
    }

    public function test_reorder_and_delete_promotes_next_primary(): void
    {
        $this->upload([
            UploadedFile::fake()->image('a.jpg', 400, 400),
            UploadedFile::fake()->image('b.jpg', 400, 400),
            UploadedFile::fake()->image('c.jpg', 400, 400),
        ])->assertCreated();
        [$a, $b, $c] = ProductImage::query()->orderBy('id')->pluck('id')->all();

        $this->putJson($this->url('/order'), ['image_ids' => [$c, $a, $b]], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.0.id', $c);
        $this->putJson($this->url('/order'), ['image_ids' => [$c, $a]], self::ORIGIN)->assertUnprocessable();

        $path = ProductImage::query()->findOrFail($a)->path;
        $this->deleteJson($this->url("/{$a}"), [], self::ORIGIN)->assertOk();

        Storage::disk('public')->assertMissing($path);
        $this->assertTrue(ProductImage::query()->findOrFail($c)->is_primary);
    }

    public function test_image_of_another_product_returns_404(): void
    {
        $other = Product::factory()->create();
        $image = ProductImage::factory()->create(['product_id' => $other->id]);

        $this->deleteJson($this->url("/{$image->id}"), [], self::ORIGIN)->assertNotFound();
        $this->assertDatabaseHas('product_images', ['id' => $image->id]);
    }

    public function test_archived_product_images_cannot_change(): void
    {
        $this->product->forceFill(['status' => ProductStatus::Archived])->save();

        $this->upload([UploadedFile::fake()->image('a.jpg', 400, 400)])->assertConflict();
    }

    public function test_without_products_manage_upload_is_forbidden(): void
    {
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));

        $this->upload([UploadedFile::fake()->image('a.jpg', 400, 400)])->assertForbidden();
    }
}
