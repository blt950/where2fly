<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EfbxClient;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use RyanChandler\LaravelCloudflareTurnstile\Rules\Turnstile;

class LoginController extends Controller
{
    /**
     * Handle a login request for the application.
     *
     * @return Response
     */
    public function login(Request $request, User $user)
    {
        $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
            'remember' => ['nullable', 'boolean'],
            'cf-turnstile-response' => ['required', new Turnstile],
        ]);

        $user = User::where('username', $request->username)->orWhere('email', $request->username)->first();
        $remember = (bool) $request->remember;

        // Check if the user exists and the password is correct
        if ($user && Hash::check($request->password, $user->password)) {

            Auth::login($user, $remember);

            // Route to the original url the user was trying to access before promoted with login
            if ($request->session()->has('url.intended')) {
                return redirect()->intended()->with('success', 'You have been logged in.');
            }

            return redirect()->route('front')->with('success', 'You have been logged in.');
        } else {
            return back()->with('error', 'Invalid login credentials. Please try again.');
        }
    }

    /**
     * Handle a logout request for the application.
     *
     * @return Response
     */
    public static function logout(Request $request)
    {
        // Auth::logout() would also cycle the remember token, signing the user's browsers out
        if (EfbxClient::sent($request)) {
            $request->user()?->currentAccessToken()?->delete();
        } else {
            Auth::logout();
        }

        return redirect()->route('front')->with('success', 'You have been logged out.');
    }

    /**
     * Show the registration form
     *
     * @return Response
     */
    public function showRegister(Request $request)
    {
        if (EfbxClient::sent($request)) {
            return Inertia::render('EfbxContinue', ['action' => 'register', 'url' => route('register')]);
        }

        return Inertia::render('Register', [
            'turnstileKey' => config('services.turnstile.key'),
            'old' => (object) $request->session()->getOldInput(),
        ])->withViewData(['title' => 'Register', 'metaDescription' => 'Register for an Where2Fly account.']);
    }

    /**
     * Show the login form
     *
     * @return Response
     */
    public function showLogin(Request $request)
    {
        // Turnstile doesn't run on efbX's origin, and no password should be typed there
        if (EfbxClient::sent($request)) {
            // Used once, or every later login would lead there too
            $next = str($request->session()->pull('url.intended', '/'))->after($request->getSchemeAndHttpHost())->start('/')->value();

            return Inertia::render('EfbxConnect', [
                // Whoever signs in next may not be an admin
                'next' => $next === route('admin', absolute: false) ? '/' : $next,
            ]);
        }

        return Inertia::render('Login', [
            'turnstileKey' => config('services.turnstile.key'),
            'old' => (object) $request->session()->getOldInput(),
        ])->withViewData(['title' => 'Login', 'metaDescription' => 'Login into your account']);
    }
}
