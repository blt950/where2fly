<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requests from the efbX app (resources/js/efbx.jsx): the website's own pages, running on efbX's
 * origin. Cookies don't reach us from there, so the login is a Bearer token; EfbxSession has the rest.
 */
class EfbxClient
{
    /**
     * Not X-W2F-Client: the first efbX app sends that one, with an API key as its Bearer token
     */
    public const HEADER = 'X-W2F-App';

    public static function sent(Request $request): bool
    {
        return str_starts_with((string) $request->header(self::HEADER), 'efbx/');
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::sent($request)) {
            return $next($request);
        }

        // The token alone says who this is
        $request->cookies->replace();
        $this->setReferer($request);

        $user = $this->tokenUser();

        if ($user) {
            Auth::setUser($user);
        }

        $response = $next($request);

        // Revoked or expired: the app forgets it
        if ($request->bearerToken() && ! $user) {
            $response->headers->set('X-W2F-Token', 'invalid');
        }

        return $response;
    }

    /**
     * Sanctum asks the website's session login first; here only the token counts
     */
    private function tokenUser(): ?Authenticatable
    {
        $guards = config('sanctum.guard');
        config(['sanctum.guard' => []]);

        try {
            return Auth::guard('sanctum')->user();
        } finally {
            config(['sanctum.guard' => $guards]);
        }
    }

    /**
     * back() follows the Referer, which is efbX's address here: the app sends its page's path instead.
     * API routes get none, nor an Origin: Sanctum takes "localhost" for our own site and wants a CSRF token.
     */
    private function setReferer(Request $request): void
    {
        if ($request->is('api/*')) {
            $request->headers->remove('Referer');
            $request->headers->remove('Origin');

            return;
        }

        $page = (string) $request->header('X-W2F-Page');
        $path = preg_match('#^/(?![/\\\\])#', $page) ? $page : '/';

        $request->headers->set('Referer', $request->getSchemeAndHttpHost() . $path);
    }
}
