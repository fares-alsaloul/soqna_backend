<?php

namespace Modules\Reels\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PublicCatalog;
use Modules\Reels\Enums\ReelStatus;
use Modules\Reels\Models\Reel;
use Modules\Reels\Models\ReelLike;
use Modules\Reels\Models\ReelView;
use Modules\Referrals\Services\VisitorService;
use Modules\Settings\Services\StoreSettings;

/**
 * The customer side of reels (P09b, FR-110, FR-112).
 *
 * - Published reels with at least one active product only (BR-194, D-149).
 * - Product price and availability come from the catalog query at display time, in the display currency (BR-195, D-80).
 * - Views, likes and shares never record a referral click or touch attribution (BR-199).
 */
class ReelFeed
{
    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly StoreSettings $settings,
        private readonly VisitorService $visitors,
    ) {}

    /** @return Builder<Reel> */
    public function visible(): Builder
    {
        return Reel::query()->where('status', ReelStatus::Published)
            ->whereHas('reelProducts.product', fn ($q) => $q->where('status', ProductStatus::Active))
            ->with('reelProducts')
            ->withCount('reelLikes')
            ->orderBy('sort_order')->orderByDesc('published_at')->orderByDesc('id');
    }

    public function find(string $publicId): Reel
    {
        return $this->visible()->where('public_id', $publicId)->first()
            ?? throw new ApiException(ErrorCode::NotFound->value, 404, 'reels.not_found');
    }

    /**
     * Catalog products of these reels, keyed by id: one query with price, stock and rating (no N+1).
     * Products outside the public catalog (inactive, hidden category) are left out.
     *
     * @param  iterable<Reel>  $reels
     * @return Collection<int, Product>
     */
    public function products(iterable $reels, string $currency): Collection
    {
        $ids = [];
        foreach ($reels as $reel) {
            foreach ($reel->reelProducts as $link) {
                $ids[] = $link->product_id;
            }
        }

        return $this->catalog->products($currency)->whereIn('products.id', array_values(array_unique($ids)))->get()->keyBy('id');
    }

    /**
     * Reel ids the user liked, among these.
     *
     * @param  list<int>  $reelIds
     * @return list<int>
     */
    public function likedBy(?User $user, array $reelIds): array
    {
        if ($user === null || $reelIds === []) {
            return [];
        }

        return array_map('intval', ReelLike::query()->where('user_id', $user->id)->whereIn('reel_id', $reelIds)->pluck('reel_id')->all());
    }

    /**
     * One view per user or visitor per reel within reels.view_dedup_minutes (D-147). A guest without a valid
     * visitor token is not counted. Returns whether this view was counted.
     */
    public function view(Reel $reel, ?User $user, ?string $visitorToken): bool
    {
        $visitorId = $user === null ? $this->visitors->find($visitorToken)?->id : null;
        if ($user === null && $visitorId === null) {
            return false;
        }
        $window = $this->settings->int('reels.view_dedup_minutes') ?? 0;

        return DB::transaction(function () use ($reel, $user, $visitorId, $window): bool {
            // Serialises views of the same viewer on this reel.
            Reel::query()->whereKey($reel->id)->lockForUpdate()->first();
            $recent = ReelView::query()->where('reel_id', $reel->id)
                ->when($user !== null, fn ($q) => $q->where('user_id', $user?->id), fn ($q) => $q->where('visitor_id', $visitorId))
                ->where('viewed_at', '>', now()->subMinutes($window))->exists();
            if ($window > 0 && $recent) {
                return false;
            }
            $view = new ReelView;
            $view->forceFill(['reel_id' => $reel->id, 'user_id' => $user?->id, 'visitor_id' => $visitorId, 'viewed_at' => now()])->save();

            return true;
        });
    }

    /** Liking twice is a no-op (primary key reel_id + user_id, D-74). */
    public function like(Reel $reel, User $user): void
    {
        ReelLike::query()->insertOrIgnore(['reel_id' => $reel->id, 'user_id' => $user->id, 'created_at' => now()]);
    }

    public function unlike(Reel $reel, User $user): void
    {
        ReelLike::query()->where('reel_id', $reel->id)->where('user_id', $user->id)->delete();
    }

    /** D-146: the share counter. The share link itself is the marketer's referral link (P12b, BR-202). */
    public function share(Reel $reel): int
    {
        Reel::query()->whereKey($reel->id)->increment('share_count');

        return (int) Reel::query()->whereKey($reel->id)->value('share_count');
    }
}
