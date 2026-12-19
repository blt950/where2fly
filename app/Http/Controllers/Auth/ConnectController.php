<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\EfbxDeviceCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The website's side of signing in to the efbX app: entering the code, approving it, and
 * disconnecting a device later.
 */
class ConnectController extends Controller
{
    /**
     * Without a code, ask for it; with one (typed, or from the QR code), ask before connecting
     */
    public function show(Request $request): Response
    {
        $typed = $request->query('code');
        $code = is_string($typed) ? EfbxDeviceCode::awaiting($typed) : null;

        return Inertia::render('Connect', [
            'request' => $code ? ['code' => $code->formatted(), 'device' => $code->device] : null,
            'typed' => is_string($typed) ? $typed : '',
            'invalid' => filled($typed) && ! $code,
        ])->withViewData(['title' => 'Connect efbX']);
    }

    public function approve(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:32']]);

        // One statement, so a code can't be approved by two accounts
        $approved = ($code = EfbxDeviceCode::awaiting($request->input('code')))
            && EfbxDeviceCode::whereKey($code->id)->whereNull('user_id')->update(['user_id' => $request->user()->id]);

        return $approved
            ? redirect()->route('user.account')->with('success', 'Connected. The efbX app signs in by itself within a few seconds.')
            : redirect()->route('connect')->with('error', 'That code has expired or was already used. Get a new one in the efbX app.');
    }

    public function disconnect(Request $request, int $token): RedirectResponse
    {
        $request->user()->tokens()->whereKey($token)->delete();

        return redirect()->route('user.account')->with('success', 'The device has been disconnected.');
    }
}
