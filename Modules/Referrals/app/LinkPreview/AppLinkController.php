<?php

namespace Modules\Referrals\LinkPreview;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Domain verification files for App Links (Android) and Universal Links (iOS), so a shared /p/… link opens the app
 * when it is installed (P12b task 7). Served as application/json with no redirect; values from .env (souqna.app.*).
 * Until the release identifiers are set, the files are valid but list no app.
 */
class AppLinkController extends Controller
{
    /** Paths the app handles; everything else on the domain stays in the browser. */
    public const APP_PATHS = ['/p/*'];

    public function assetLinks(): JsonResponse
    {
        $package = (string) config('souqna.app.android_package');
        $fingerprints = (array) config('souqna.app.android_sha256_fingerprints');

        $statements = $package === '' || $fingerprints === [] ? [] : [[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => $package,
                'sha256_cert_fingerprints' => array_values($fingerprints),
            ],
        ]];

        return $this->json($statements);
    }

    public function appleAppSiteAssociation(): JsonResponse
    {
        $team = (string) config('souqna.app.ios_team_id');
        $bundle = (string) config('souqna.app.ios_bundle_id');

        $details = $team === '' || $bundle === '' ? [] : [[
            'appIDs' => [$team.'.'.$bundle],
            'components' => array_map(fn (string $path) => ['/' => $path], self::APP_PATHS),
        ]];

        return $this->json(['applinks' => ['details' => $details]]);
    }

    /** @param  array<int|string, mixed>  $data */
    private function json(array $data): JsonResponse
    {
        return response()->json($data, 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'public, max-age=3600',
        ], JSON_UNESCAPED_SLASHES);
    }
}
