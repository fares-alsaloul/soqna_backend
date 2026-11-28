<?php

namespace Modules\Reels\Contracts;

use Modules\Reels\Models\Reel;

/**
 * Processes an uploaded reel on the queue (D-144): compression and several qualities once a video provider is
 * chosen (Cloudflare Stream or Bunny Stream encode for free). Swappable in the container.
 */
interface ReelVideoProcessor
{
    public function process(Reel $reel): void;
}
