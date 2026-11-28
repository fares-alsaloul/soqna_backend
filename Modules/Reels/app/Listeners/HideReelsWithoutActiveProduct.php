<?php

namespace Modules\Reels\Listeners;

use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Events\ProductStatusChanged;
use Modules\Reels\Services\ReelService;

/** D-148: a product leaving "active" hides published reels with no active product left. No automatic re-publish. */
class HideReelsWithoutActiveProduct
{
    public function __construct(private readonly ReelService $reels) {}

    public function handle(ProductStatusChanged $event): void
    {
        if ($event->from === ProductStatus::Active && $event->to !== ProductStatus::Active) {
            $this->reels->hideWithoutActiveProduct($event->productId);
        }
    }
}
