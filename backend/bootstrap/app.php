<?php

use App\ExternalIdentityCallbackRelay;
use App\ExternalIdentityLoginService;
use App\Http\Middleware\EnsureActiveCatalogUser;
use App\Http\Middleware\EnsurePlatformSuperadmin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Apple returns its OAuth authorization result as a cross-site POST.
        // This endpoint validates the provider's signed identity token plus an
        // encrypted, HTTPS-only nonce cookie; normal browser routes keep CSRF.
        $middleware->preventRequestForgery(except: [
            'api/v1/catalog/auth-identities/apple/callback',
        ]);

        $middleware->redirectGuestsTo(
            fn (Request $request): ?string => $request->is('api/*') ? null : route('login'),
        );

        $middleware->alias([
            'catalog.active-user' => EnsureActiveCatalogUser::class,
            'platform.superadmin' => EnsurePlatformSuperadmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
         * An OAuth provider callback carries a short-lived authorization code
         * in its URL. Never leave that URL on a generic Laravel error page.
         * This is a narrowly scoped last-resort guard for failures that occur
         * before the callback controller can produce its fixed relay result.
         */
        $exceptions->render(function (Throwable $exception, Request $request) {
            $provider = $request->route('provider');

            if (! $request->is('api/v1/catalog/auth-identities/*/callback')
                || ! is_string($provider)
                || ! in_array($provider, ['google', 'microsoft', 'apple'], true)) {
                return null;
            }

            // Logging must not be allowed to resurrect the error page if the
            // configured log destination is temporarily unavailable.
            try {
                Log::error('External identity provider callback escaped its controller.', [
                    'provider' => $provider,
                    'exception' => class_basename($exception),
                    // Keep diagnostics actionable without recording exception
                    // text, which may carry OAuth response data.
                    'origin' => basename($exception->getFile()).':'.$exception->getLine(),
                ]);
            } catch (Throwable) {
                // The safe browser response below takes priority over logging.
            }

            try {
                $result = ExternalIdentityLoginService::isExternalLoginState($request->input('state'))
                    ? 'login-failed'
                    : 'failed';

                return app(ExternalIdentityCallbackRelay::class)->redirect($result);
            } catch (Throwable) {
                // A malformed frontend configuration must still not disclose
                // the callback URL or provider response in an error page.
                return response('', 204)
                    ->header('Cache-Control', 'no-store, private')
                    ->header('Pragma', 'no-cache')
                    ->header('Referrer-Policy', 'no-referrer')
                    ->header('X-Robots-Tag', 'noindex, nofollow');
            }
        });
    })->create();
