<?php

namespace App\Providers;

use App\Mixins\CollectionAirportFilter;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Collection::mixin(new CollectionAirportFilter);

        // A random-anchor search can run up to 20 full searches, so it gets a tighter per-IP cap than the global 50/min
        RateLimiter::for('api-search', fn (Request $request) => Limit::perMinute(10)->by('api-search|' . $request->ip()));

        // Starting a sign-in needs no login. Polling gets more: one every five seconds, for a household
        RateLimiter::for('efbx-device', fn (Request $request) => Limit::perMinute(10)->by('efbx-device|' . $request->ip()));
        RateLimiter::for('efbx-token', fn (Request $request) => Limit::perMinute(45)->by('efbx-token|' . $request->ip()));
        // Guessing codes
        RateLimiter::for('connect', fn (Request $request) => Limit::perMinute(15)->by('connect|' . $request->user()?->id));

        Sanctum::authenticateAccessTokensUsing(fn (PersonalAccessToken $token, bool $isValid) => $isValid
            && ($token->last_used_at ?? $token->created_at)->gt(now()->subDays(User::TOKEN_IDLE_DAYS)));

        VerifyEmail::toMailUsing(function (object $notifiable, string $url) {
            return (new MailMessage)
                ->subject('Verify Email Address')
                ->line('Thank you for registering an account with Where2Fly! To complete the registration process, please verify your email address by clicking the button below.')
                ->action('Verify Email Address', $url)
                ->line('If you did not create this account, no further action is required and your account will be deleted if not verified after a few days.');
        });
    }
}
