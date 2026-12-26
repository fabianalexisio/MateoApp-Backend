<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\ExternalIdentityCallbackRelay;
use App\ExternalIdentityLoginService;
use App\ExternalIdentityProviderService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExternalIdentityLoginController extends Controller
{
    /**
     * Exposes only providers that are both enabled and fully configured.
     * It never reveals identifiers, secrets, tenant values or callback URLs.
     */
    public function index(ExternalIdentityProviderService $identityProviders): JsonResponse
    {
        $providers = [];

        foreach (['google', 'microsoft'] as $provider) {
            try {
                $identityProviders->assertProviderReady($provider);
                $providers[] = $provider;
            } catch (Throwable $exception) {
                Log::warning('External identity login provider is unavailable.', [
                    'provider' => $provider,
                    'exception' => class_basename($exception),
                ]);

                // An unconfigured provider is intentionally absent from login.
            }
        }

        return response()->json(['data' => ['providers' => $providers]]);
    }

    public function redirect(
        Request $request,
        string $provider,
        ExternalIdentityProviderService $identityProviders,
        ExternalIdentityLoginService $externalLogins,
        ExternalIdentityCallbackRelay $callbackRelay,
    ): RedirectResponse {
        try {
            $identityProviders->assertProviderReady($provider);
            $loginStart = $externalLogins->start($provider, $request->ip());

            return $identityProviders->redirectForState($provider, $loginStart['state']);
        } catch (Throwable $exception) {
            Log::warning('External identity login could not start.', [
                'provider' => $provider,
                'exception' => class_basename($exception),
            ]);

            return $callbackRelay->redirect('login-failed');
        }
    }
}
