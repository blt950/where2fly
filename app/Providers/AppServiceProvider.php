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
use Illuminate\Support\Str;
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

        $this->configureRateLimits();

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

    private function configureRateLimits(): void
    {
        $byIp = fn (int $perMinute) => fn (Request $request) => Limit::perMinute($perMinute)->by($request->ip());
        $byUser = fn (int $perMinute) => fn (Request $request) => Limit::perMinute($perMinute)->by($request->user()?->id ?? $request->ip());

        // Pages. Links prefetch on hover, so these count more than clicks; Cloudflare limits bursts
        RateLimiter::for('search-pages', $byIp(40));
        RateLimiter::for('scenery-pages', $byIp(30));
        RateLimiter::for('efbx-boot', $byIp(30));

        // Accounts
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('user|' . Str::lower(json_encode($request->input('username'))) . '|' . $request->ip()),
            Limit::perMinute(20)->by('ip|' . $request->ip()),
        ]);
        RateLimiter::for('register', $byIp(5));
        RateLimiter::for('recovery', $byIp(5));
        RateLimiter::for('saving', $byUser(30));

        // The whole API shares one allowance, except the map's cards: an airport click asks two or three
        RateLimiter::for('api', $byUser(50));
        RateLimiter::for('map-cards', $byUser(120));
        // Each one asks the scenery providers
        RateLimiter::for('map-scenery', $byUser(40));

        // A random-anchor search can run up to 20 full searches, so it gets a tighter per-IP cap than the global 50/min
        RateLimiter::for('api-search', fn (Request $request) => Limit::perMinute(10)->by('api-search|' . $request->ip()));

        // Starting a sign-in needs no login. Polling gets more: one every five seconds, for a household
        RateLimiter::for('efbx-device', fn (Request $request) => Limit::perMinute(10)->by('efbx-device|' . $request->ip()));
        RateLimiter::for('efbx-token', fn (Request $request) => Limit::perMinute(45)->by('efbx-token|' . $request->ip()));
        // Guessing codes
        RateLimiter::for('connect', fn (Request $request) => Limit::perMinute(15)->by('connect|' . $request->user()?->id));
    }
}
