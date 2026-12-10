<?php

namespace App\Providers;

use App\Mixins\CollectionAirportFilter;
use App\Models\ApiKey;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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

        $this->configureApiKeyRateLimits();

        VerifyEmail::toMailUsing(function (object $notifiable, string $url) {
            return (new MailMessage)
                ->subject('Verify Email Address')
                ->line('Thank you for registering an account with Where2Fly! To complete the registration process, please verify your email address by clicking the button below.')
                ->action('Verify Email Address', $url)
                ->line('If you did not create this account, no further action is required and your account will be deleted if not verified after a few days.');
        });
    }

    /**
     * Per-key limits on top of the global per-IP throttle. Keyed on the bearer token, not a resolved
     * ApiKey: middleware priority sorting runs throttles before api-token. Keyless requests get the IP limit only.
     */
    private function configureApiKeyRateLimits(): void
    {
        $perKey = fn (string $limitConfig) => function (Request $request) use ($limitConfig) {
            $token = (string) $request->bearerToken();
            if ($token === '' || ApiKey::isUnthrottledKey($token)) {
                return Limit::none();
            }

            return Limit::perMinute(config('services.api_limits.' . $limitConfig))->by('api-key:' . hash('sha256', $token));
        };

        RateLimiter::for('api-key', $perKey('per_key'));
        RateLimiter::for('api-key-search', $perKey('search_per_key'));
    }
}
