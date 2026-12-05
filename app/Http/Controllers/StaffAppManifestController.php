<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * The staff app: the panel saved to a phone's home screen opens full screen, as an app. Linked from the staff pages
 * only (the sign-in and /app), never from the members' website, so a member's phone offers no staff app. It starts at
 * /app, which sends each role to its own first screen (DashboardController::index), and the icon is the club's
 * approved square icon from public/brand, untouched.
 */
class StaffAppManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'id' => '/app',
            'name' => config('app.name').' — فريق العمل',
            'short_name' => config('app.name'),
            'description' => 'لوحة فريق العمل: الاستقبال، الحصص والجلسات، التغذية، ونقطة البيع.',
            'lang' => 'ar',
            'dir' => 'rtl',
            'start_url' => '/app',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#ffffff',
            'theme_color' => '#ffffff',
            'icons' => [
                ['src' => asset('brand/alopera-gym-icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('brand/alopera-gym-icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ],
        ], 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=3600',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
