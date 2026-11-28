<?php

namespace Modules\Catalog\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Models\Category;
use Throwable;

/**
 * The picture of a category (shown as an image tile in the app, the web store and the panel).
 * One image per category, cropped to 4:3 (800 × 600) and saved as WebP at categories/{id}/{name}.webp.
 * Replacing or removing it deletes the old file. Same disk as product images (D-47).
 */
class CategoryImageService
{
    public const WIDTH = 800;

    public const HEIGHT = 600;

    public function __construct(private readonly AuditLogger $audit) {}

    public function upload(Category $category, UploadedFile $file): Category
    {
        $min = (int) config('souqna.catalog.images.min_dimension');
        $maxDim = (int) config('souqna.catalog.images.max_dimension');

        try {
            $image = (new ImageManager(new Driver))->read($file->getRealPath());
        } catch (Throwable) {
            throw $this->invalid(__('catalog.image_invalid'));
        }
        if (min($image->width(), $image->height()) < $min || max($image->width(), $image->height()) > $maxDim) {
            throw $this->invalid(__('catalog.image_dimensions', ['min' => $min, 'max' => $maxDim]));
        }

        $binary = (string) $image->cover(self::WIDTH, self::HEIGHT)->toWebp(85);
        $disk = Storage::disk((string) config('souqna.catalog.images.disk'));
        $path = 'categories/'.$category->id.'/'.Str::lower((string) Str::ulid()).'.webp';
        $disk->put($path, $binary);

        $old = $category->image_path;
        try {
            $category->forceFill(['image_path' => $path])->save();
        } catch (Throwable $e) {
            $disk->delete($path);
            throw $e;
        }
        if ($old !== null && $old !== '') {
            $disk->delete($old);
        }

        $this->audit->record('categories.image.uploaded', $category, before: ['image_path' => $old], after: ['image_path' => $path]);

        return $category->refresh();
    }

    public function remove(Category $category): Category
    {
        $old = $category->image_path;
        if ($old === null || $old === '') {
            return $category;
        }

        $category->forceFill(['image_path' => null])->save();
        Storage::disk((string) config('souqna.catalog.images.disk'))->delete($old);
        $this->audit->record('categories.image.removed', $category, before: ['image_path' => $old]);

        return $category->refresh();
    }

    private function invalid(string $message): ApiException
    {
        return new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['image' => [$message]]);
    }
}
