<?php

namespace App\Providers;

use App\ExternalIdentityCallbackRelay;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use SocialiteProviders\Apple\Provider as AppleProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\Provider as MicrosoftProvider;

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
        // Google is included by Laravel Socialite itself. The maintained
        // Microsoft and Apple adapters register their drivers through this
        // event, but remain unavailable until their feature flags are enabled.
        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('microsoft', MicrosoftProvider::class);
            $event->extendSocialite('apple', AppleProvider::class);
        });

        RateLimiter::for('catalog-login', function (Request $request): array {
            $email = Str::lower(trim((string) $request->input('email', '')));

            return [
                Limit::perMinute(10)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('account:'.$request->ip().'|'.$email),
            ];
        });

        RateLimiter::for('catalog-external-login', function (Request $request): Limit {
            return Limit::perMinute(5)
                ->by('external-login:'.$request->ip())
                ->response(function (Request $request, array $headers) {
                    return app(ExternalIdentityCallbackRelay::class)
                        ->redirect('login-failed')
                        ->withHeaders($headers);
                });
        });

        RateLimiter::for('catalog-console-assets', function (Request $request): Limit {
            return Limit::perMinute(10)->by('console-assets:'.$request->user()?->id.'|'.$request->ip());
        });

        RateLimiter::for('catalog-identity-links', function (Request $request): Limit {
            return Limit::perHour(3)->by('identity-links:'.$request->user()?->id.'|'.$request->ip());
        });

        RateLimiter::for('catalog-identity-confirmations', function (Request $request): Limit {
            return Limit::perMinute(6)->by('identity-confirmations:'.$request->user()?->id.'|'.$request->ip());
        });

        RateLimiter::for('catalog-identity-callbacks', function (Request $request): Limit {
            return Limit::perMinute(30)->by('identity-callbacks:'.$request->ip());
        });
    }
}
