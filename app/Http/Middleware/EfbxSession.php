<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session, carried in a header for the efbX app. There it only holds form state (flash messages,
 * old input, errors, the CSRF token), never a login. The website keeps its cookie.
 */
class EfbxSession extends StartSession
{
    public const HEADER = 'X-W2F-Session';

    private const MARKER = 'efbx_app';

    public function getSession(Request $request)
    {
        $session = parent::getSession($request);

        if (EfbxClient::sent($request)) {
            $session->setId($request->header(self::HEADER));
        }

        return $session;
    }

    protected function startSession(Request $request, $session)
    {
        parent::startSession($request, $session);

        if (EfbxClient::sent($request)) {
            if (! $session->has(self::MARKER)) {
                // An unused id stays: the browser resends it when it follows a redirect by itself.
                // One that has a session is the website's, and gets a new, empty one instead.
                if ($session->getHandler()->read($session->getId()) !== '') {
                    $session->setId(null);
                }

                $session->flush();
                $session->regenerateToken();
                $session->put(self::MARKER, true);
            }

            // The password hash is AuthenticateSession's, for the last user of this session: tokens end by
            // themselves at a reset, and the next user would be signed out by it
            $session->forget([Auth::guard('web')->getName(), 'password_hash_web']);
        }

        return $session;
    }

    protected function addCookieToResponse(Response $response, $session)
    {
        if ($session->has(self::MARKER)) {
            $response->headers->set(self::HEADER, $session->getId());

            return;
        }

        parent::addCookieToResponse($response, $session);
    }
}
