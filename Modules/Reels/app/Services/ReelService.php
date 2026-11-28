<?php

namespace Modules\Reels\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Reels\Enums\ReelStatus;
use Modules\Reels\Jobs\ProcessReelVideo;
use Modules\Reels\Models\Reel;
use Modules\Reels\Models\ReelProduct;
use Throwable;

/**
 * The admin side of reels (P09b, FR-109, FR-111). Only staff with reels.manage upload (D-73, BR-200).
 *
 * - Storage: REELS_DISK, local until a video provider is chosen; NOT production-ready (D-143).
 * - A new reel is a draft linked to one or more products with one primary product (D-149, BR-202).
 * - Processing runs on the queue after the commit (D-144). Every action is audited.
 */
class ReelService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public static function disk(): string
    {
        return (string) config('souqna.reels.disk', 'public');
    }

    /** @param  list<string>  $productIds  public ids */
    public function upload(User $staff, UploadedFile $video, int $durationSeconds, UploadedFile $thumbnail, array $productIds, ?string $primaryId, int $sortOrder = 0): Reel
    {
        $products = $this->products($productIds);
        $primaryId ??= $productIds[0];

        $disk = Storage::disk(self::disk());
        $name = Str::lower((string) Str::ulid());
        $videoPath = 'reels/videos/'.$name.'.mp4';
        $thumbPath = 'reels/thumbnails/'.$name.'.'.match ((string) (new \finfo(FILEINFO_MIME_TYPE))->file($thumbnail->getRealPath())) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        $stream = fopen($video->getRealPath(), 'rb');
        $disk->put($videoPath, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }
        $disk->put($thumbPath, (string) file_get_contents($thumbnail->getRealPath()));

        try {
            $reel = DB::transaction(function () use ($staff, $video, $durationSeconds, $videoPath, $thumbPath, $products, $primaryId, $sortOrder): Reel {
                $reel = new Reel;
                $reel->forceFill([
                    'video_path' => $videoPath,
                    'thumbnail_path' => $thumbPath,
                    'duration_seconds' => $durationSeconds,
                    'size_bytes' => (int) $video->getSize(),
                    'status' => ReelStatus::Draft,
                    'sort_order' => $sortOrder,
                    'uploaded_by' => $staff->id,
                ])->save();
                $this->link($reel, $products, $primaryId);

                $this->audit->record('reels.uploaded', $reel, after: [
                    'products' => array_values(array_map(fn (Product $p): string => $p->public_id, $products)),
                    'primary_product' => $primaryId, 'duration_seconds' => $durationSeconds, 'size_bytes' => (int) $video->getSize(),
                ], actor: $staff);
                ProcessReelVideo::dispatch($reel->id)->afterCommit();

                return $reel;
            });
        } catch (Throwable $e) {
            $disk->delete([$videoPath, $thumbPath]);
            throw $e;
        }

        return $reel->refresh();
    }

    /**
     * PATCH /admin/reels/{id}: sort order, products, and a state change (state machine §12, D-150).
     *
     * - published: from draft or hidden, needs at least one active linked product (BR-194).
     * - hidden: from published. archived: from draft or hidden, final; counters are kept.
     * - Products of a published reel can change only if one stays active. An archived reel cannot change.
     *
     * @param  array{status?: string|null, sort_order?: int|null, product_ids?: list<string>|null, primary_product_id?: string|null}  $data
     */
    public function update(Reel $reel, array $data, User $staff): Reel
    {
        $products = isset($data['product_ids']) ? $this->products($data['product_ids']) : null;

        return DB::transaction(function () use ($reel, $data, $staff, $products): Reel {
            $locked = Reel::query()->whereKey($reel->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ReelStatus::Archived) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'reels.archived');
            }
            $before = $this->snapshot($locked);

            if ($products !== null) {
                $primary = $data['primary_product_id'] ?? array_key_first($products);
                if (! isset($products[$primary])) {
                    throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'reels.primary_not_linked', errors: [
                        'primary_product_id' => [__('reels.primary_not_linked')],
                    ]);
                }
                $this->link($locked, $products, (string) $primary);
            } elseif (isset($data['primary_product_id'])) {
                $this->setPrimary($locked, $data['primary_product_id']);
            }
            if (isset($data['sort_order'])) {
                $locked->forceFill(['sort_order' => (int) $data['sort_order']]);
            }

            $to = isset($data['status']) ? ReelStatus::from($data['status']) : null;
            if ($to !== null && $to !== $locked->status) {
                $this->transition($locked, $to);
            }
            if ($locked->status === ReelStatus::Published && ! $this->hasActiveProduct($locked)) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'reels.needs_active_product');
            }
            $locked->save();

            $after = $this->snapshot($locked);
            $action = match (true) {
                $before['status'] !== $after['status'] => 'reels.'.$after['status'],
                default => 'reels.updated',
            };
            $this->audit->record($action, $locked, before: $before, after: $after, actor: $staff);

            return $locked;
        });
    }

    /**
     * D-148: hides every published reel linked to this product that has no active product left. System action, audited.
     *
     * @return int reels hidden
     */
    public function hideWithoutActiveProduct(int $productId): int
    {
        $ids = Reel::query()->where('status', ReelStatus::Published)
            ->whereHas('reelProducts', fn ($q) => $q->where('product_id', $productId))->pluck('id');

        $hidden = 0;
        foreach ($ids as $id) {
            $done = DB::transaction(function () use ($id): bool {
                $reel = Reel::query()->whereKey($id)->lockForUpdate()->first();
                if ($reel === null || $reel->status !== ReelStatus::Published || $this->hasActiveProduct($reel)) {
                    return false;
                }
                $reel->forceFill(['status' => ReelStatus::Hidden])->save();
                $this->audit->record('reels.auto_hidden', $reel, before: ['status' => ReelStatus::Published->value], after: ['status' => ReelStatus::Hidden->value, 'reason' => 'no_active_product']);

                return true;
            });
            if ($done) {
                $hidden++;
            }
        }

        return $hidden;
    }

    public function hasActiveProduct(Reel $reel): bool
    {
        return ReelProduct::query()->where('reel_id', $reel->id)
            ->whereHas('product', fn ($q) => $q->where('status', ProductStatus::Active))->exists();
    }

    private function transition(Reel $reel, ReelStatus $to): void
    {
        $allowed = match ($reel->status) {
            ReelStatus::Draft => [ReelStatus::Published, ReelStatus::Archived],
            ReelStatus::Published => [ReelStatus::Hidden],
            ReelStatus::Hidden => [ReelStatus::Published, ReelStatus::Archived],
            ReelStatus::Archived => [],
        };
        if (! in_array($to, $allowed, true)) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'reels.transition_not_allowed', [
                'from' => $reel->status->value, 'to' => $to->value,
            ]);
        }
        $reel->forceFill(['status' => $to]);
        if ($to === ReelStatus::Published) {
            $reel->forceFill(['published_at' => now()]);
        }
    }

    private function setPrimary(Reel $reel, string $productPublicId): void
    {
        $productId = Product::query()->where('public_id', $productPublicId)->value('id');
        $linked = $productId !== null && ReelProduct::query()->where('reel_id', $reel->id)->where('product_id', $productId)->exists();
        if (! $linked) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'reels.primary_not_linked', errors: [
                'primary_product_id' => [__('reels.primary_not_linked')],
            ]);
        }
        // Two statements: the unique primary guard never sees two primaries.
        ReelProduct::query()->where('reel_id', $reel->id)->update(['is_primary' => false]);
        ReelProduct::query()->where('reel_id', $reel->id)->where('product_id', $productId)->update(['is_primary' => true]);
    }

    /** @return array<string, mixed> */
    private function snapshot(Reel $reel): array
    {
        $links = DB::table('reel_products')->where('reel_id', $reel->id)->join('products', 'products.id', '=', 'reel_products.product_id')
            ->orderBy('products.public_id')->get(['products.public_id', 'reel_products.is_primary']);
        $primary = $links->first(fn (object $link): bool => (bool) $link->is_primary);

        return [
            'status' => $reel->status->value,
            'sort_order' => $reel->sort_order,
            'products' => $links->pluck('public_id')->all(),
            'primary_product' => $primary->public_id ?? null,
        ];
    }

    /**
     * Existing, not archived products by public id, in the order given.
     *
     * @param  list<string>  $publicIds
     * @return array<string, Product>
     */
    public function products(array $publicIds): array
    {
        $found = Product::query()->whereIn('public_id', $publicIds)->where('status', '!=', ProductStatus::Archived)->get()->keyBy('public_id');
        $missing = array_values(array_diff($publicIds, $found->keys()->all()));
        if ($missing !== []) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'reels.product_not_found', errors: [
                'product_ids' => [__('reels.product_not_found')],
            ]);
        }

        $ordered = [];
        foreach ($publicIds as $id) {
            $ordered[$id] = $found[$id];
        }

        return $ordered;
    }

    /**
     * Replaces the reel's products; exactly one is primary (uq_reel_one_primary).
     *
     * @param  array<string, Product>  $products  keyed by public id
     */
    public function link(Reel $reel, array $products, string $primaryId): void
    {
        ReelProduct::query()->where('reel_id', $reel->id)->delete();
        foreach ($products as $publicId => $product) {
            ReelProduct::query()->create(['reel_id' => $reel->id, 'product_id' => $product->id, 'is_primary' => $publicId === $primaryId]);
        }
    }
}
