<?php

namespace Modules\Reels\Services;

use Illuminate\Support\Facades\Log;
use Modules\Reels\Contracts\ReelVideoProcessor;
use Modules\Reels\Models\Reel;

/**
 * Default processor (D-143, D-144): keeps the uploaded MP4 as it is. No compression and no extra qualities.
 * NOT production-ready: replace it with the chosen video provider's encoder before launch.
 */
class PassThroughReelVideoProcessor implements ReelVideoProcessor
{
    public function process(Reel $reel): void
    {
        Log::info('reels.processed_pass_through', ['reel' => $reel->public_id]);
    }
}
