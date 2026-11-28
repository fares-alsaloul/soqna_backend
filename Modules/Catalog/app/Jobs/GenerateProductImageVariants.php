<?php

namespace Modules\Catalog\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Services\ProductImageService;

/** Builds the thumb, medium and Open Graph (D-11) variants of one product image. Safe to run again. */
class GenerateProductImageVariants implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $imageId) {}

    public function handle(): void
    {
        $image = ProductImage::query()->find($this->imageId);
        if ($image === null) {
            return; // deleted before the job ran
        }

        $disk = Storage::disk((string) config('souqna.catalog.images.disk'));
        $manager = new ImageManager(new Driver);
        $source = (string) $disk->get($image->path);

        /** @var array<string, array{width: int, height: int, fit: string, quality: int}> $variants */
        $variants = config('souqna.catalog.images.variants');

        foreach (ProductImageService::variantPaths($image->path) as $name => $path) {
            $spec = $variants[$name];
            $img = $manager->read($source);

            $spec['fit'] === 'cover'
                ? $img->cover($spec['width'], $spec['height'])
                : $img->scaleDown($spec['width'], $spec['height']);

            $encoded = $name === 'og' ? $img->toJpeg($spec['quality']) : $img->toWebp($spec['quality']);
            $disk->put($path, (string) $encoded);
        }
    }
}
