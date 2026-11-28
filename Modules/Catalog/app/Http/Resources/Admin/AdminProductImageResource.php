<?php

namespace Modules\Catalog\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Services\ProductImageService;

/** A product image with the URLs of its variants. */
class AdminProductImageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ProductImage $image */
        $image = $this->resource;
        $disk = Storage::disk((string) config('souqna.catalog.images.disk'));

        return [
            'id' => $image->id,
            'url' => $disk->url($image->path),
            'variants' => array_map(fn (string $path) => $disk->url($path), ProductImageService::variantPaths($image->path)),
            'sort_order' => $image->sort_order,
            'is_primary' => $image->is_primary,
        ];
    }
}
