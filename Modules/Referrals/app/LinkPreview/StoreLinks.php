<?php

namespace Modules\Referrals\LinkPreview;

/**
 * Store buttons on the landing page (D-12).
 *
 * Android: the Google Play link carries the short code in the install referrer ("r=SQ-XXXXX"), which the app sends to
 * POST /referrals/install-referrer after the first launch. iOS has no referrer: the page shows the code to type.
 * Identifiers come from .env (souqna.app.*); a button is hidden while its value is not set.
 */
class StoreLinks
{
    /** @return array{play: string|null, app_store: string|null} */
    public function for(?string $shortCode): array
    {
        $package = (string) config('souqna.app.android_package');
        $play = null;
        if ($package !== '') {
            $referrer = http_build_query(array_filter(['r' => $shortCode, 'utm_source' => 'souqna_landing']));
            $play = 'https://play.google.com/store/apps/details?'.http_build_query(['id' => $package, 'referrer' => $referrer]);
        }

        $appStore = (string) config('souqna.app.app_store_url');

        return ['play' => $play, 'app_store' => $appStore !== '' ? $appStore : null];
    }
}
