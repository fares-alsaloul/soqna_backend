<?php

namespace Modules\Promotions\Services;

use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Promotions\Enums\PromoLinkType;
use Modules\Promotions\Models\PromoAd;
use Throwable;

/**
 * Promo ads (D-162): create, change, replace an image, delete. Every change is audited.
 *
 * Images are decoded and re-encoded (a file that is not really an image is rejected, EXIF is dropped)
 * into two WebP sizes: promo/{publicId}/{name}.webp and {name}_small.webp.
 */
class PromoAdService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data  validated fields */
    public function create(User $staff, array $data, UploadedFile $image, ?UploadedFile $imageEn): PromoAd
    {
        $this->assertLink($data);
        $ad = new PromoAd;
        $ad->fill($this->fields($data));
        $ad->created_by = $staff->id;
        $ad->public_id = $ad->newUniqueId();

        $written = [];
        try {
            DB::transaction(function () use ($ad, $image, $imageEn, &$written): void {
                $written = [...$written, ...$this->storeImage($ad, $image, 'ar')];
                if ($imageEn !== null) {
                    $written = [...$written, ...$this->storeImage($ad, $imageEn, 'en')];
                }
                $ad->save();
            });
        } catch (Throwable $e) {
            $this->disk()->delete($written);
            throw $e;
        }

        $this->audit->record('promo_ads.created', $ad, after: $this->snapshot($ad), actor: $staff);

        return $ad;
    }

    /** @param  array<string, mixed>  $data  validated fields (any subset) */
    public function update(User $staff, PromoAd $ad, array $data): PromoAd
    {
        $before = $this->snapshot($ad);
        $merged = array_merge([
            'link_type' => $ad->link_type->value,
            'link_value' => $ad->link_value,
            'starts_at' => $ad->starts_at,
            'ends_at' => $ad->ends_at,
            'frequency' => $ad->frequency->value,
            'frequency_days' => $ad->frequency_days,
        ], $data);
        $this->assertLink($merged);
        $this->assertDates($merged);

        $ad->fill($this->fields($data));
        if (($data['remove_image_en'] ?? false) === true) {
            $old = array_filter([$ad->image_en_path, $ad->image_en_small_path]);
            $ad->forceFill(['image_en_path' => null, 'image_en_small_path' => null, 'image_en_width' => null, 'image_en_height' => null]);
            $ad->save();
            $this->disk()->delete($old);
        } else {
            $ad->save();
        }

        $this->audit->record('promo_ads.updated', $ad, before: $before, after: $this->snapshot($ad), actor: $staff);

        return $ad;
    }

    /** Replaces the Arabic ("ar") or English ("en") image. */
    public function replaceImage(User $staff, PromoAd $ad, UploadedFile $file, string $lang): PromoAd
    {
        $old = $lang === 'en'
            ? array_filter([$ad->image_en_path, $ad->image_en_small_path])
            : [$ad->image_path, $ad->image_small_path];

        $written = $this->storeImage($ad, $file, $lang);
        try {
            $ad->save();
        } catch (Throwable $e) {
            $this->disk()->delete($written);
            throw $e;
        }
        $this->disk()->delete($old);

        $this->audit->record('promo_ads.image_replaced', $ad, after: ['lang' => $lang], actor: $staff);

        return $ad;
    }

    public function delete(User $staff, PromoAd $ad): void
    {
        $before = $this->snapshot($ad);
        $files = array_filter([$ad->image_path, $ad->image_small_path, $ad->image_en_path, $ad->image_en_small_path]);
        $ad->delete();
        $this->disk()->delete($files);

        $this->audit->record('promo_ads.deleted', $ad, before: $before, actor: $staff);
    }

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('promotions.images.disk'));
    }

    /**
     * Decodes, checks and writes one image in two sizes; sets the paths on the ad (not saved).
     *
     * @return list<string> the paths written
     */
    private function storeImage(PromoAd $ad, UploadedFile $file, string $lang): array
    {
        $field = $lang === 'en' ? 'image_en' : 'image';
        $manager = new ImageManager(new Driver);
        try {
            $image = $manager->read($file->getRealPath());
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => __('promotions.image_invalid')]);
        }

        $min = (int) config('promotions.images.min_dimension');
        $max = (int) config('promotions.images.max_dimension');
        if (min($image->width(), $image->height()) < $min || max($image->width(), $image->height()) > $max) {
            throw ValidationException::withMessages([$field => __('promotions.image_dimensions', ['min' => $min, 'max' => $max])]);
        }

        $large = (int) config('promotions.images.large');
        $small = (int) config('promotions.images.small');
        $image->scaleDown($large, $large);
        $width = $image->width();
        $height = $image->height();
        $largeBinary = (string) $image->toWebp(85);
        $smallBinary = (string) $image->scaleDown($small, $small)->toWebp(78);

        $name = 'promo/'.$ad->public_id.'/'.Str::lower((string) Str::ulid());
        $paths = ["$name.webp", "{$name}_small.webp"];
        $disk = $this->disk();
        $disk->put($paths[0], $largeBinary);
        $disk->put($paths[1], $smallBinary);

        $prefix = $lang === 'en' ? 'image_en_' : 'image_';
        $ad->forceFill([
            "{$prefix}path" => $paths[0],
            "{$prefix}small_path" => $paths[1],
            "{$prefix}width" => $width,
            "{$prefix}height" => $height,
        ]);

        return $paths;
    }

    /** @param  array<string, mixed>  $data */
    private function fields(array $data): array
    {
        $out = array_intersect_key($data, array_flip([
            'name', 'placement', 'link_type', 'link_value', 'audience', 'frequency', 'frequency_days',
            'auto_close_seconds', 'starts_at', 'ends_at', 'is_active', 'priority',
        ]));
        if (($out['link_type'] ?? null) === PromoLinkType::None->value) {
            $out['link_value'] = null;
        }
        if (isset($out['frequency']) && $out['frequency'] !== 'every_n_days') {
            $out['frequency_days'] = null;
        }

        return $out;
    }

    /** The link must point somewhere real: an active product, an active category, a store path or an https URL. */
    private function assertLink(array $data): void
    {
        $type = PromoLinkType::tryFrom((string) ($data['link_type'] ?? 'none')) ?? PromoLinkType::None;
        $value = isset($data['link_value']) ? trim((string) $data['link_value']) : '';
        if ($type === PromoLinkType::None) {
            return;
        }
        $ok = match ($type) {
            PromoLinkType::Product => Product::query()->where('public_id', $value)->where('status', ProductStatus::Active)->exists(),
            PromoLinkType::Category => ctype_digit($value) && Category::query()->whereKey((int) $value)->where('is_active', true)->exists(),
            PromoLinkType::Path => (bool) preg_match('#^/(products|categories)(/[A-Za-z0-9\-]+)?(\?[A-Za-z0-9=&%\-_.+]*)?$#', $value),
            PromoLinkType::Url => str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false,
        };
        if (! $ok) {
            throw ValidationException::withMessages(['link_value' => __("promotions.link_invalid.{$type->value}")]);
        }
    }

    private function assertDates(array $data): void
    {
        if ($data['ends_at'] !== null && strtotime((string) $data['ends_at']) <= strtotime((string) $data['starts_at'])) {
            throw ValidationException::withMessages(['ends_at' => __('promotions.ends_before_start')]);
        }
        if ($data['frequency'] === 'every_n_days' && empty($data['frequency_days'])) {
            throw ValidationException::withMessages(['frequency_days' => __('validation.required', ['attribute' => 'frequency_days'])]);
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(PromoAd $ad): array
    {
        return [
            'name' => $ad->name,
            'placement' => $ad->placement?->value,
            'link_type' => $ad->link_type?->value,
            'link_value' => $ad->link_value,
            'audience' => $ad->audience?->value,
            'frequency' => $ad->frequency?->value,
            'frequency_days' => $ad->frequency_days,
            'auto_close_seconds' => $ad->auto_close_seconds,
            'starts_at' => $ad->starts_at?->toIso8601String(),
            'ends_at' => $ad->ends_at?->toIso8601String(),
            'is_active' => $ad->is_active,
            'priority' => $ad->priority,
            'has_image_en' => $ad->image_en_path !== null,
        ];
    }
}
