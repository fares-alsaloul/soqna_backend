<?php

namespace Tests\Feature\Catalog;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\CategoryTranslation;
use Tests\Feature\Auth\AuthTestCase;

/** The category picture: uploaded from the panel, shown as a tile in the app and the web store. */
class CategoryImageTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('souqna.catalog.images.disk'));
        $this->category = Category::factory()->create(['is_active' => true]);
        CategoryTranslation::factory()->create(['category_id' => $this->category->id, 'locale' => 'ar', 'name' => 'مطبخ']);
    }

    private function url(): string
    {
        return "/api/v1/admin/categories/{$this->category->id}/image";
    }

    public function test_upload_crops_to_4_by_3_replaces_the_old_one_and_shows_publicly(): void
    {
        $this->actingAsStaff($this->userWithRoles(['products_manager']));
        $disk = Storage::disk((string) config('souqna.catalog.images.disk'));

        $first = $this->post($this->url(), ['image' => UploadedFile::fake()->image('a.jpg', 1200, 800)], self::ORIGIN)
            ->assertOk()->json('data');
        $this->assertNotNull($first['image_url']);
        $disk->assertExists($first['image_path']);
        [$w, $h] = getimagesizefromstring((string) $disk->get($first['image_path'])) ?: [0, 0];
        $this->assertSame([800, 600], [$w, $h]);

        $second = $this->post($this->url(), ['image' => UploadedFile::fake()->image('b.png', 800, 800)], self::ORIGIN)
            ->assertOk()->json('data');
        $disk->assertMissing($first['image_path']);
        $disk->assertExists($second['image_path']);

        $this->app['auth']->forgetGuards();
        $public = collect($this->getJson('/api/v1/categories')->assertOk()->json('data'))->firstWhere('id', $this->category->id);
        $this->assertStringEndsWith($second['image_path'], (string) $public['image_url']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'categories.image.uploaded']);
    }

    public function test_remove_deletes_the_file(): void
    {
        $this->actingAsStaff($this->userWithRoles(['products_manager']));
        $path = $this->post($this->url(), ['image' => UploadedFile::fake()->image('a.jpg', 600, 600)], self::ORIGIN)->json('data.image_path');

        $this->deleteJson($this->url(), [], self::ORIGIN)->assertOk()->assertJsonPath('data.image_url', null);
        Storage::disk((string) config('souqna.catalog.images.disk'))->assertMissing($path);
    }

    public function test_bad_files_and_staff_without_permission_are_refused(): void
    {
        $this->actingAsStaff($this->userWithRoles(['products_manager']));
        $this->post($this->url(), ['image' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], self::ORIGIN + ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->post($this->url(), ['image' => UploadedFile::fake()->image('tiny.jpg', 100, 100)], self::ORIGIN + ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image', 'errors');

        $this->actingAsStaff($this->userWithRoles(['warehouse_staff']));
        $this->post($this->url(), ['image' => UploadedFile::fake()->image('a.jpg', 600, 600)], self::ORIGIN + ['Accept' => 'application/json'])
            ->assertForbidden();
    }
}
