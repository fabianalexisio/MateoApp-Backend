<?php

namespace App;

use Illuminate\Http\RedirectResponse;
use RuntimeException;

/**
 * Produces the only browser-facing response allowed after an OAuth callback.
 *
 * Provider callbacks can contain a one-time authorization code. They must
 * never fall through to a framework error page or expose provider diagnostics
 * to the browser. The relay receives only a fixed outcome and informs the
 * already-open MateoApp console through a same-origin BroadcastChannel.
 */
class ExternalIdentityCallbackRelay
{
    /** @var list<string> */
    private const RESULTS = ['check-email', 'failed', 'login-success', 'login-failed'];

    public function redirect(string $result): RedirectResponse
    {
        if (! in_array($result, self::RESULTS, true)) {
            throw new RuntimeException('El resultado de retorno no es válido.');
        }

        $frontendUrl = config('app.frontend_url');

        if (! is_string($frontendUrl) || filter_var($frontendUrl, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('La URL del frontend no está configurada.');
        }

        $relayUrl = match ($result) {
            'login-success' => rtrim($frontendUrl, '/').'/external-login-return.html?external-login=success',
            'login-failed' => rtrim($frontendUrl, '/').'/external-login-return.html?external-login=failed',
            default => rtrim($frontendUrl, '/').'/identity-link-return.html?identity-link='.rawurlencode($result),
        };

        return redirect()->away($relayUrl)
            // A callback URL can contain a one-time code. Never cache it or
            // send it as a Referer to the static console origin.
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
