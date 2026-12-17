<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\EfbxDeviceCode;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The efbX app's side of signing in. Field and error names are RFC 8628's.
 */
class EfbxDeviceController extends Controller
{
    // An iPad in efbX says it's a Mac, but a mobile one (seen in DevEnv, 2026-12-17)
    private const DEVICES = ['/iPad|Macintosh.*Mobile\//' => 'iPad', '/iPhone/' => 'iPhone', '/Android/' => 'Android', '/Windows/' => 'Windows', '/Macintosh/' => 'Mac', '/Linux/' => 'Linux'];

    /**
     * Start: the codes to show and to poll with
     */
    public function store(Request $request): JsonResponse
    {
        $platform = collect(self::DEVICES)->first(fn ($name, $pattern) => preg_match($pattern, (string) $request->userAgent()));

        [$code, $secret] = EfbxDeviceCode::issue($platform ? "efbX on {$platform}" : 'efbX');

        return response()->json([
            'device_code' => $secret,
            'user_code' => $code->formatted(),
            'verification_uri' => route('connect'),
            'verification_uri_complete' => route('connect', ['code' => $code->formatted()]),
            'expires_in' => EfbxDeviceCode::LIFETIME_MINUTES * 60,
            'interval' => EfbxDeviceCode::POLL_INTERVAL,
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Poll: the token, once, as soon as the code is approved
     */
    public function token(Request $request): JsonResponse
    {
        $secret = $request->validate(['device_code' => ['required', 'string', 'max:128']])['device_code'];

        // Locked, so two polls at once can't both collect the token
        [$status, $body] = DB::transaction(function () use ($secret) {
            $code = EfbxDeviceCode::active()->where('device_code', hash('sha256', $secret))->lockForUpdate()->first();

            if (! $code) {
                return [400, ['error' => 'expired_token']];
            }

            if ($code->user_id) {
                $token = User::findOrFail($code->user_id)->createToken($code->device)->plainTextToken;
                $code->delete();

                return [200, ['access_token' => $token, 'token_type' => 'Bearer']];
            }

            // A second of slack: the app's timer and the network are never exact
            $tooSoon = $code->last_polled_at?->gt(now()->subSeconds(EfbxDeviceCode::POLL_INTERVAL - 1));
            $code->update(['last_polled_at' => now()]);

            return [400, ['error' => $tooSoon ? 'slow_down' : 'authorization_pending']];
        });

        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
