<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\ApiLog;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ApiToken
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response|RedirectResponse)  $next
     * @param  string  $args  'efbx' limits the route to client app keys
     * @return Response|RedirectResponse
     */
    public function handle(Request $request, Closure $next, $args = '')
    {

        // Authenticate by searching for the key, check if middleware requires edit rights and compare to key access
        $key = ApiKey::where('key', $request->bearerToken())->first();

        if ($key == null || ($request->getClientIp() != $key->ip_address && $key->ip_address != '*')) {
            return response()->json([
                'message' => 'Unauthorized. Request from: ' . $request->getClientIp(),
            ], 401);
        }

        if ($key->disabled == true) {
            return response()->json([
                'message' => 'Token temporarily suspended',
            ], 403);
        }

        if ($args === 'efbx' && ! ApiKey::isEfbxKey($key->key)) {
            return response()->json([
                'message' => 'Token does not have access to this endpoint',
            ], 403);
        }

        // Update last used
        $key->update(['last_used_at' => now()]);

        ApiLog::create([
            'api_key_id' => $key->id,
            'endpoint' => $request->path(),
            'client' => self::header($request, 'X-W2F-Client', 64),
            'metadata' => self::header($request, 'X-W2F-Metadata', 255),
        ]);

        return $next($request);
    }

    /**
     * An optional identification header for the log: X-W2F-Client names the app build ("efbx/1.0.0"),
     * X-W2F-Metadata carries client-defined data such as an install id. Blank or absent is stored as null.
     */
    private static function header(Request $request, string $name, int $maxLength): ?string
    {
        $value = trim((string) $request->header($name));

        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }
}
