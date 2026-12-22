<?php

namespace App\Http\Controllers;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Vite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tighten\Ziggy\Ziggy;

/**
 * What the efbX app needs before its first page, and the website has in its HTML (layouts/header):
 * the current build, the routes, and where errors and statistics go.
 */
class EfbxBootController extends Controller
{
    private const ENTRY = 'resources/js/efbx.jsx';

    public function __invoke(Request $request, HandleInertiaRequests $inertia): JsonResponse
    {
        return response()->json([
            'version' => $inertia->version($request),
            'appVersion' => config('app.version'),
            'script' => $this->builtScript(),
            'ziggy' => (new Ziggy)->toArray(),
            'sentry' => [
                'dsn' => config('sentry.dsn'),
                'release' => config('sentry.release'),
                'environment' => config('sentry.environment') ?: config('app.env'),
            ],
            // The website's own, as in layouts/tracking: the app is told apart by its hostname, `efbx`
            'umami' => config(app()->isProduction() ? 'umami.website_id_prod' : 'umami.website_id_dev'),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Always the build, also while `npm run dev` runs: the dev server's script needs a preamble that
     * only the website's HTML has, and its 127.0.0.1 address is out of an iPad's reach
     */
    private function builtScript(): string
    {
        return (new Vite)->useHotFile(storage_path('framework/no-vite-hot-file'))->asset(self::ENTRY);
    }
}
