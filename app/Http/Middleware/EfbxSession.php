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
            // A website session's id sent as the header gets a new, empty session instead
            if (! $session->has(self::MARKER)) {
                $session->flush();
                $session->setId(null);
                $session->regenerateToken();
                $session->put(self::MARKER, true);
            }

            $session->forget(Auth::guard('web')->getName());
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
