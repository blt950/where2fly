<?php

namespace App\Http\Controllers;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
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
            'script' => Vite::asset(self::ENTRY),
            'ziggy' => (new Ziggy)->toArray(),
            'sentry' => [
                'dsn' => config('sentry.dsn'),
                'release' => config('sentry.release'),
                'environment' => config('sentry.environment') ?: config('app.env'),
            ],
            'umami' => config('umami.website_id_efbx'),
        ])->header('Cache-Control', 'no-store');
    }
}
