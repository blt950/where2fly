<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EfbxClient;
use App\Models\Scenery;
use App\Models\User;
use App\Models\UserList;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Sanctum\PersonalAccessToken;
use RyanChandler\LaravelCloudflareTurnstile\Rules\Turnstile;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UserController extends Controller
{
    /**
     * Handle a registration request for the application.
     *
     * @return Response
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            // Login takes a username or an email: one that looks like someone's email could shut them out
            'username' => ['required', 'string', 'min:2', 'max:32', 'not_regex:/@/', 'unique:' . User::class],
            'email' => ['required', 'string', 'lowercase', 'email', 'indisposable', 'max:255', 'unique:' . User::class],
            'password' => ['required', 'confirmed', 'min:8', 'max:255'],
            'cf-turnstile-response' => ['required', new Turnstile],
            'privacy_policy' => ['accepted'],
        ], ['username.not_regex' => 'The username can\'t contain an @.']);

        $user = User::create($data);
        if ($user) {
            Auth::login($user);

            // Sends the verification email. The account exists by now, so a mail outage must not look like a failure
            try {
                event(new Registered($user));
            } catch (TransportExceptionInterface $e) {
                report($e);

                return redirect()->route('front')->with('warning', 'Your account has been created, but we couldn\'t send the verification email. Please try again in a few minutes.');
            }

            return redirect()->route('front')->with('success', 'Your account has been created. Check your email to verify your account.');
        } else {
            return redirect()->route('front')->with('error', 'An error occurred while creating your account. Please try again later.');
        }
    }

    /**
     * Show the user profile
     *
     * @return Response
     */
    public function show(Request $request)
    {
        $current = $request->user()->currentAccessToken();

        return Inertia::render('Account', [
            'recoveryUrl' => route('account.recovery', absolute: false),
            'devices' => $request->user()->tokens()->latest('id')->get()->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'connectedAt' => $token->created_at->toDateString(),
                'lastUsedAt' => $token->last_used_at?->toDateString(),
                'current' => $current instanceof PersonalAccessToken && $current->is($token),
            ]),
        ])->withViewData(['title' => 'Account']);
    }

    /**
     * Handle a user deletion request
     *
     * @return Response
     */
    public function destroy(Request $request)
    {
        $user = $request->user();
        $user->delete();

        return redirect()->route('front')->with('success', 'Your account and all data has been deleted.');
    }

    /**
     * Verification process: Show a verification notice to the user based on the previous URL
     *
     * @return Response
     */
    public function verifyNotice(Request $request)
    {
        if ($request->session()->previousUrl() === route('register')) {
            return redirect()->route('front')->with('success', 'Your account has been created. Check your email to verify your account.');
        } else {
            return redirect()->route('front')->with('error', 'Please verify your account first.');
        }
    }

    /**
     * Verification process: Verify the email and redirect the user
     *
     * @return Response
     */
    public function verifyEmail(EmailVerificationRequest $request)
    {
        $request->fulfill();

        // Back to what they registered for, such as connecting efbX
        return redirect()->intended(route('front'))->with('success', 'Your email has been verified.');
    }

    /**
     * Verification process: Resend the email verification link
     *
     * @return Response
     */
    public function verifyResendEmail(Request $request)
    {
        try {
            $request->user()->sendEmailVerificationNotification();
        } catch (TransportExceptionInterface $e) {
            report($e);

            return back()->with('error', 'We couldn\'t send the verification email. Please try again later.');
        }

        return back()->with('success', 'Verification link sent! Check your email to verify your account.');
    }

    /**
     * Reset process: Show the password reset form
     *
     * @return Response
     */
    public function resetRequestForm(Request $request)
    {
        if (EfbxClient::sent($request)) {
            return Inertia::render('EfbxContinue', ['action' => 'recovery', 'url' => route('account.recovery')]);
        }

        return Inertia::render('AccountRecovery', [
            'old' => (object) $request->session()->getOldInput(),
        ])->withViewData(['title' => 'Reset Account']);
    }

    /**
     * Reset process: Show the password reset form
     *
     * @param  string  $token
     * @return Response
     */
    public function resetForm(Request $request, $token)
    {
        return Inertia::render('PasswordReset', [
            'token' => $token,
            'email' => $request->session()->getOldInput('email', $request->query('email')),
        ])->withViewData(['title' => 'Reset Account']);
    }

    /**
     * Reset process: Send the password reset link
     *
     * @return Response
     */
    public function resetSendLink(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        Password::sendResetLink($request->only('email'));

        // The same whatever happened, or it would tell who has an account
        return back()->with('success', 'If that email has an account, we\'ve sent a password reset link. It can take a minute to arrive.');
    }

    /**
     * Reset process: Reset the password based on the input form
     *
     * @return Response
     */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => 'required|min:8|confirmed',
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->setRememberToken(Str::random(60));

                $user->save();
                $user->tokens()->delete();

                event(new PasswordReset($user));
            }
        );

        return $status === Password::PASSWORD_RESET
                    ? redirect()->route('login')->with('success', __($status))
                    // Not which of the two is wrong: an unknown email would tell who has an account
                    : back()->with('error', 'This password reset link is invalid or has expired.');
    }

    /**
     * Show admin
     */
    public function showAdmin()
    {
        $this->authorize('showAdmin', User::class);

        return Inertia::render('Admin', [
            'stats' => ['users' => User::count(), 'lists' => UserList::count(), 'sceneries' => Scenery::count()],
            'contributions' => Scenery::where('published', false)->with('simulator', 'developer', 'suggestedByUser')->get()
                ->map(fn (Scenery $scenery) => [
                    'id' => $scenery->id,
                    'simulator' => $scenery->simulator->shortened_name,
                    'icao' => $scenery->developer->icao,
                    'suggestedBy' => $scenery->suggestedByUser?->username ?? 'System',
                ]),
        ])->withViewData(['title' => 'Admin']);
    }
}
