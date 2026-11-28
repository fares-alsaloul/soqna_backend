<?php

namespace Modules\Catalog\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Jobs\GenerateProductImageVariants;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Support\ProductCacheVersion;
use Throwable;

/**
 * Product images (P09): upload, one primary image, order, delete.
 *
 * Each upload is decoded and re-encoded, so a file that is not really an image is rejected
 * and metadata such as EXIF location is dropped. Variants are generated on the queue.
 * Paths: products/{publicId}/{name}.webp, variants {name}_{variant}.webp (og: .jpg).
 */
class ProductImageService
{
    private const MASTER_MAX = 2000;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<UploadedFile>  $files
     * @return list<ProductImage>
     */
    public function upload(Product $product, array $files): array
    {
        $max = (int) config('souqna.catalog.images.max_per_product');
        if ($product->productImages()->count() + count($files) > $max) {
            throw $this->invalid('images', __('catalog.images_limit', ['max' => $max]));
        }

        $manager = new ImageManager(new Driver);
        $disk = Storage::disk((string) config('souqna.catalog.images.disk'));
        $min = (int) config('souqna.catalog.images.min_dimension');
        $maxDim = (int) config('souqna.catalog.images.max_dimension');

        $prepared = [];
        foreach ($files as $index => $file) {
            try {
                $image = $manager->read($file->getRealPath());
            } catch (Throwable) {
                throw $this->invalid("images.$index", __('catalog.image_invalid'));
            }

            if (min($image->width(), $image->height()) < $min || max($image->width(), $image->height()) > $maxDim) {
                throw $this->invalid("images.$index", __('catalog.image_dimensions', ['min' => $min, 'max' => $maxDim]));
            }

            $image->scaleDown(self::MASTER_MAX, self::MASTER_MAX);
            $prepared[] = (string) $image->toWebp(90);
        }

        $stored = [];
        try {
            $images = DB::transaction(function () use ($product, $prepared, $disk, &$stored): array {
                Product::query()->whereKey($product->id)->lockForUpdate()->first();

                $hasPrimary = $product->productImages()->where('is_primary', true)->exists();
                $order = (int) $product->productImages()->max('sort_order');
                $images = [];

                foreach ($prepared as $binary) {
                    $path = 'products/'.$product->public_id.'/'.Str::lower((string) Str::ulid()).'.webp';
                    $disk->put($path, $binary);
                    $stored[] = $path;

                    $image = new ProductImage;
                    $image->forceFill([
                        'product_id' => $product->id,
                        'path' => $path,
                        'sort_order' => ++$order,
                        'is_primary' => ! $hasPrimary,
                    ])->save();
                    $hasPrimary = true;
                    $images[] = $image;
                }

                return $images;
            });
        } catch (Throwable $e) {
            $disk->delete($stored);
            throw $e;
        }

        foreach ($images as $image) {
            GenerateProductImageVariants::dispatch($image->id)->afterCommit();
        }

        ProductCacheVersion::bump($product->id);
        $this->audit->record('products.images.uploaded', $product, after: ['paths' => array_map(fn (ProductImage $i) => $i->path, $images)]);

        return $images;
    }

    /** Makes this image the only primary image of its product. */
    public function makePrimary(ProductImage $image): void
    {
        DB::transaction(function () use ($image): void {
            Product::query()->whereKey($image->product_id)->lockForUpdate()->first();
            // Clear first: the unique index allows one primary image per product.
            ProductImage::query()->where('product_id', $image->product_id)->where('is_primary', true)->update(['is_primary' => false]);
            $image->forceFill(['is_primary' => true])->save();
        });

        ProductCacheVersion::bump($image->product_id);
    }

    /** @param  list<int>  $imageIds  every image of the product, in the new order */
    public function reorder(Product $product, array $imageIds): void
    {
        $current = $product->productImages()->pluck('id')->sort()->values()->all();
        $given = collect($imageIds)->sort()->values()->all();

        if ($current !== $given) {
            throw $this->invalid('image_ids', __('catalog.images_reorder_mismatch'));
        }

        DB::transaction(function () use ($imageIds): void {
            foreach ($imageIds as $position => $id) {
                ProductImage::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });

        ProductCacheVersion::bump($product->id);
    }

    /** Deletes the image and its files. If it was primary, the next image in order becomes primary. */
    public function delete(ProductImage $image): void
    {
        $product = $image->product;

        DB::transaction(function () use ($image): void {
            Product::query()->whereKey($image->product_id)->lockForUpdate()->first();
            $image->delete();

            if ($image->is_primary) {
                $next = ProductImage::query()->where('product_id', $image->product_id)->orderBy('sort_order')->orderBy('id')->first();
                $next?->forceFill(['is_primary' => true])->save();
            }
        });

        Storage::disk((string) config('souqna.catalog.images.disk'))->delete([$image->path, ...array_values(self::variantPaths($image->path))]);
        ProductCacheVersion::bump($image->product_id);
        $this->audit->record('products.images.deleted', $product, before: ['path' => $image->path]);
    }

    /** @return array<string, string> variant name => path */
    public static function variantPaths(string $path): array
    {
        $base = Str::beforeLast($path, '.');
        $paths = [];

        /** @var array<string, mixed> $variants */
        $variants = config('souqna.catalog.images.variants');
        foreach (array_keys($variants) as $name) {
            $paths[$name] = $base.'_'.$name.($name === 'og' ? '.jpg' : '.webp');
        }

        return $paths;
    }

    private function invalid(string $field, string $message): ApiException
    {
        return new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [$field => [$message]]);
    }
}
