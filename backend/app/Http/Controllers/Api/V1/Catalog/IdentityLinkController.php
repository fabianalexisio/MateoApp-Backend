<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\ExternalIdentityLinkService;
use App\ExternalIdentityProviderService;
use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmIdentityLinkAttemptRequest;
use App\Http\Requests\StartIdentityLinkAttemptRequest;
use App\Http\Resources\UserAuthIdentityResource;
use App\Http\Resources\UserIdentityLinkAttemptResource;
use App\Models\UserAuthIdentity;
use App\Models\UserIdentityLinkAttempt;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class IdentityLinkController extends Controller
{
    public function index(Request $request, ExternalIdentityLinkService $identityLinks): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => [
                'identities' => UserAuthIdentityResource::collection(
                    $user->authIdentities()->whereNull('revoked_at')->orderByDesc('linked_at')->get(),
                ),
                'link_attempts' => UserIdentityLinkAttemptResource::collection(
                    $user->identityLinkAttempts()
                        ->whereIn('status', ['pending', 'returned'])
                        ->orderByDesc('created_at')
                        ->get(),
                ),
                'enabled_providers' => $identityLinks->enabledProviderKeys(),
            ],
        ]);
    }

    public function store(StartIdentityLinkAttemptRequest $request, ExternalIdentityLinkService $identityLinks): JsonResponse
    {
        $provider = $request->string('provider')->toString();

        if (! $identityLinks->providerIsEnabled($provider)) {
            return response()->json(['message' => 'Este proveedor todavía no está habilitado.'], 409);
        }

        return response()->json([
            'message' => 'La vinculación debe iniciarse desde la redirección segura del proveedor.',
        ], 409);
    }

    public function redirect(
        Request $request,
        string $provider,
        ExternalIdentityProviderService $identityProviders,
    ): RedirectResponse|JsonResponse {
        try {
            return $identityProviders->begin($request->user(), $provider, $request);
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function confirm(
        ConfirmIdentityLinkAttemptRequest $request,
        UserIdentityLinkAttempt $identityLinkAttempt,
        ExternalIdentityLinkService $identityLinks,
    ): JsonResponse {
        if ($identityLinkAttempt->user_id !== $request->user()->id) {
            abort(404);
        }

        try {
            $identity = $identityLinks->confirm(
                $request->user(),
                $identityLinkAttempt,
                $request->string('code')->toString(),
                $request->ip(),
            );
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return (new UserAuthIdentityResource($identity))
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(
        Request $request,
        UserIdentityLinkAttempt $identityLinkAttempt,
        ExternalIdentityLinkService $identityLinks,
    ): JsonResponse {
        if ($identityLinkAttempt->user_id !== $request->user()->id) {
            abort(404);
        }

        try {
            $attempt = $identityLinks->cancel($request->user(), $identityLinkAttempt, $request->ip());
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return (new UserIdentityLinkAttemptResource($attempt))->response();
    }

    /**
     * Revokes one of the authenticated person's external identities. Requiring
     * the current password provides a fresh local proof before a sensitive
     * access method is removed; the row remains as an audit-safe revocation.
     */
    public function revoke(
        Request $request,
        UserAuthIdentity $userAuthIdentity,
        ExternalIdentityLinkService $identityLinks,
    ): JsonResponse {
        if ($userAuthIdentity->user_id !== $request->user()->id) {
            abort(404);
        }

        $data = $request->validate([
            'current_password' => ['required', 'string'],
        ]);

        if (! Hash::check($data['current_password'], $request->user()->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Contraseña actual incorrecta.',
            ]);
        }

        try {
            $identity = $identityLinks->revoke($request->user(), $userAuthIdentity, $request->ip());
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return (new UserAuthIdentityResource($identity))->response();
    }
}
