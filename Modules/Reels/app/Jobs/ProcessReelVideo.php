<?php

namespace Modules\Reels\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Reels\Contracts\ReelVideoProcessor;
use Modules\Reels\Models\Reel;

/** Queued after an upload (D-144). An archived or missing reel is skipped. */
class ProcessReelVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $reelId) {}

    public function handle(ReelVideoProcessor $processor): void
    {
        $reel = Reel::query()->find($this->reelId);
        if ($reel === null) {
            return;
        }

        $processor->process($reel);
    }
}
