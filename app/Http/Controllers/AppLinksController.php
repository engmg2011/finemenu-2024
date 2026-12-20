<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * Files iOS and Android read to let the app open login QR links itself instead of the browser.
 * The app ids are in config/login_qr.php; without them the files don't exist (404).
 */
class AppLinksController extends Controller
{
    public function apple(): JsonResponse
    {
        $appIds = config('login_qr.ios_app_ids');
        abort_if(!$appIds, 404);

        return response()->json(['applinks' => ['details' => [[
            'appIDs' => $appIds,
            'components' => [['/' => '/api/business/*/branches/*/login-qr']],
        ]]]], 200, [], JSON_UNESCAPED_SLASHES);
    }

    public function android(): JsonResponse
    {
        $fingerprints = [];
        foreach (config('login_qr.android_apps') as $app) {
            [$package, $fingerprint] = array_pad(array_map('trim', explode('=', $app, 2)), 2, null);
            if ($package && $fingerprint)
                $fingerprints[$package][] = $fingerprint;
        }
        abort_if(!$fingerprints, 404);

        return response()->json(array_map(fn($package, $prints) => [
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => $package,
                'sha256_cert_fingerprints' => $prints,
            ],
        ], array_keys($fingerprints), $fingerprints));
    }
}
