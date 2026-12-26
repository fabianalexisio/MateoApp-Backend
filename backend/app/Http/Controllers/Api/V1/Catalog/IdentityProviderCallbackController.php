<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\ExternalIdentityCallbackRelay;
use App\ExternalIdentityLinkService;
use App\ExternalIdentityLoginService;
use App\ExternalIdentityProviderService;
use App\Http\Controllers\Controller;
use DomainException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class IdentityProviderCallbackController extends Controller
{
    public function __invoke(
        Request $request,
        string $provider,
        ExternalIdentityProviderService $identityProviders,
        ExternalIdentityLinkService $identityLinks,
        ExternalIdentityLoginService $externalLogins,
        ExternalIdentityCallbackRelay $callbackRelay,
    ): RedirectResponse {
        $state = $request->input('state');
        $safeState = is_string($state) && mb_strlen($state) <= 512 ? $state : null;

        if (ExternalIdentityLoginService::isExternalLoginState($safeState)) {
            return $this->completeExternalLogin(
                $request,
                $provider,
                $safeState,
                $identityProviders,
                $externalLogins,
                $callbackRelay,
            );
        }

        $failureStage = 'provider_exchange';

        try {
            $identity = $identityProviders->resolveCallback($provider);
            $failureStage = 'attempt_validation';
            $attempt = $identityLinks->recordValidatedProviderReturn(
                $provider,
                $this->requiredState($safeState),
                $identity['issuer'],
                $identity['subject'],
                $request->ip(),
            );
            $failureStage = 'email_challenge';
            $identityLinks->requestEmailConfirmation(
                $attempt->user,
                $attempt,
                $identity['email'],
                $request->ip(),
            );

            return $callbackRelay->redirect('check-email');
        } catch (Throwable $exception) {
            /*
             * A provider error must never become a white error page merely
             * because recording the failed attempt also encounters trouble.
             * Closing the attempt is best-effort; the fixed relay result is
             * the browser-facing contract for every callback failure.
             */
            try {
                $identityLinks->failByState($provider, $safeState, $request->ip(), $failureStage);
            } catch (Throwable $cleanupException) {
                Log::error('External identity provider callback cleanup failed.', [
                    'provider' => $provider,
                    'stage' => $failureStage,
                    ...$this->safeFailureContext($cleanupException),
                ]);
            }

            // Provider errors can contain authorization responses. Do not pass
            // them to the frontend and do not report their full text to logs.
            Log::warning('External identity provider callback failed.', [
                'provider' => $provider,
                'category' => $exception instanceof DomainException ? 'validation' : 'provider',
                'stage' => $failureStage,
                ...$this->safeFailureContext($exception),
            ]);

            return $callbackRelay->redirect('failed');
        }
    }

    private function completeExternalLogin(
        Request $request,
        string $provider,
        string $state,
        ExternalIdentityProviderService $identityProviders,
        ExternalIdentityLoginService $externalLogins,
        ExternalIdentityCallbackRelay $callbackRelay,
    ): RedirectResponse {
        try {
            $identity = $identityProviders->resolveCallback($provider);
            $user = $externalLogins->complete(
                $provider,
                $state,
                $identity['issuer'],
                $identity['subject'],
                $request->ip(),
            );

            auth()->login($user);
            $request->session()->regenerate();
            $request->session()->regenerateToken();

            return $callbackRelay->redirect('login-success');
        } catch (Throwable $exception) {
            try {
                $externalLogins->failByState($provider, $state, $request->ip());
            } catch (Throwable $cleanupException) {
                Log::error('External identity login callback cleanup failed.', [
                    'provider' => $provider,
                    ...$this->safeFailureContext($cleanupException),
                ]);
            }

            Log::warning('External identity login callback failed.', [
                'provider' => $provider,
                'category' => $exception instanceof DomainException ? 'validation' : 'provider',
                ...$this->safeFailureContext($exception),
            ]);

            return $callbackRelay->redirect('login-failed');
        }
    }

    private function requiredState(?string $state): string
    {
        if ($state === null || $state === '') {
            throw new DomainException('La respuesta del proveedor no incluye un estado válido.');
        }

        return $state;
    }

    /**
     * Produces narrowly scoped diagnostics for an upstream OAuth failure.
     *
     * OAuth responses and exception messages can contain authorization codes,
     * tokens, callback URLs, or user attributes. Operational logs therefore
     * retain only a request class, HTTP status, a protocol error name and its
     * numeric provider codes. Those values are enough to distinguish a bad
     * client secret from an expired or reused authorization code.
     *
     * @return array<string, int|string|list<int>>
     */
    private function safeFailureContext(Throwable $exception): array
    {
        $context = [
            'exception' => class_basename($exception),
        ];

        /*
         * Guzzle 7 exposes hasResponse() on RequestException; Guzzle 8 moved
         * response access to its response-exception subclasses. Checking the
         * capability instead keeps diagnostics compatible with both supported
         * transport versions and, crucially, prevents diagnostics from
         * becoming the callback failure.
         */
        if (! $exception instanceof RequestException || ! method_exists($exception, 'getResponse')) {
            return $context;
        }

        $response = $exception->getResponse();

        if ($response === null) {
            return $context;
        }

        $context['upstream_status'] = $response->getStatusCode();

        try {
            $payload = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $context;
        }

        if (! is_array($payload)) {
            return $context;
        }

        $error = $payload['error'] ?? null;

        if (is_string($error) && preg_match('/\A[a-z0-9_.-]{1,80}\z/i', $error) === 1) {
            $context['upstream_error'] = $error;
        }

        $errorCodes = $payload['error_codes'] ?? null;

        if (is_array($errorCodes)) {
            $safeCodes = array_values(array_filter(
                array_slice($errorCodes, 0, 5),
                static fn (mixed $code): bool => is_int($code) || (is_string($code) && ctype_digit($code)),
            ));

            if ($safeCodes !== []) {
                $context['upstream_error_codes'] = array_map(static fn (int|string $code): int => (int) $code, $safeCodes);
            }
        }

        return $context;
    }
}
