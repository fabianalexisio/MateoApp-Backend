<?php

namespace App;

use App\Models\User;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use RuntimeException;

/**
 * Owns the short-lived browser exchange with OAuth/OIDC providers.
 *
 * Access, refresh and ID tokens are intentionally consumed only in-process to
 * obtain the provider identity. They are never persisted, returned to the
 * browser, or written to audit records.
 */
class ExternalIdentityProviderService
{
    public function __construct(private ExternalIdentityLinkService $identityLinks) {}

    public function begin(User $user, string $provider, Request $request): RedirectResponse
    {
        $this->assertProviderReady($provider);

        $linkStart = $this->identityLinks->start($user, $provider, $request->ip());

        /*
         * MateoApp owns the OAuth state: it generates an unpredictable value,
         * stores only its HMAC, and later consumes it exactly once against the
         * pending database attempt. Do not add Socialite's session-backed state
         * check on top of that. The front-end and callback intentionally live on
         * different subdomains, and a missing transient session cookie would
         * otherwise reject a valid provider return before our server-owned state
         * validation can run.
         */
        return $this->redirectForState($provider, $linkStart['state']);
    }

    public function redirectForState(string $provider, string $state): RedirectResponse
    {
        $this->assertProviderReady($provider);

        $driver = $this->driver($provider)
            ->stateless()
            ->scopes($this->scopes($provider));

        if ($provider === 'apple') {
            /**
             * Apple sends its callback as a cross-site POST. cookieNonce()
             * gives it a narrowly scoped, encrypted HTTPS nonce cookie,
             * instead of weakening every MateoApp session cookie to SameSite=None.
             */
            return $driver
                ->cookieNonce()
                ->with(['state' => $state])
                ->redirect();
        }

        return $driver
            ->with(['state' => $state])
            ->redirect();
    }

    /**
     * @return array{issuer: string, subject: string, email: string}
     */
    public function resolveCallback(string $provider): array
    {
        $this->assertProviderReady($provider);
        // See begin(): MateoApp validates its own one-time state after the
        // provider exchange, so Socialite must not require a session cookie.
        $driver = $this->driver($provider)->stateless();

        if ($provider === 'apple') {
            $driver->cookieNonce();
        }

        $socialUser = $driver->user();
        $subject = trim((string) $socialUser->getId());
        $email = $this->validatedEmail($socialUser);

        if ($subject === '') {
            throw new DomainException('El proveedor no entregó un identificador de cuenta válido.');
        }

        return [
            'issuer' => $this->issuerFor($provider, $driver),
            'subject' => $subject,
            'email' => $email,
        ];
    }

    public function assertProviderReady(string $provider): void
    {
        if (! $this->identityLinks->providerIsEnabled($provider)) {
            throw new DomainException('Este proveedor todavía no está habilitado.');
        }

        $configuration = config('services.'.$provider);

        if (! is_array($configuration)) {
            throw new RuntimeException('La configuración del proveedor de identidad no está disponible.');
        }

        foreach (['client_id', 'redirect'] as $requiredKey) {
            if (! filled($configuration[$requiredKey] ?? null)) {
                throw new DomainException('Este proveedor todavía no está listo para usarse.');
            }
        }

        $redirect = (string) $configuration['redirect'];
        $redirectParts = parse_url($redirect);

        if (($redirectParts['scheme'] ?? null) !== 'https' || ! isset($redirectParts['host'])) {
            throw new DomainException('La URL de retorno del proveedor debe usar HTTPS.');
        }

        if ($provider === 'apple') {
            $hasStaticClientSecret = filled($configuration['client_secret'] ?? null);
            $hasKeyMaterial = filled($configuration['team_id'] ?? null)
                && filled($configuration['key_id'] ?? null)
                && filled($configuration['private_key'] ?? null);

            if (! $hasStaticClientSecret && ! $hasKeyMaterial) {
                throw new DomainException('Este proveedor todavía no está listo para usarse.');
            }

            return;
        }

        if (! filled($configuration['client_secret'] ?? null)) {
            throw new DomainException('Este proveedor todavía no está listo para usarse.');
        }
    }

    private function driver(string $provider): AbstractProvider
    {
        $driverName = config("identity_links.providers.{$provider}.driver");

        if (! is_string($driverName) || $driverName === '') {
            throw new RuntimeException('No hay un adaptador de identidad configurado.');
        }

        $driver = Socialite::driver($driverName);

        if (! $driver instanceof AbstractProvider) {
            throw new RuntimeException('El adaptador de identidad no es compatible.');
        }

        return $driver;
    }

    /**
     * @return list<string>
     */
    private function scopes(string $provider): array
    {
        $scopes = config("identity_links.providers.{$provider}.scopes", []);

        if (! is_array($scopes) || $scopes === [] || ! array_is_list($scopes)) {
            throw new RuntimeException('Los permisos del proveedor no están configurados.');
        }

        return array_values(array_filter($scopes, 'is_string'));
    }

    private function issuerFor(string $provider, AbstractProvider $driver): string
    {
        if ($provider !== 'microsoft') {
            $issuer = config("identity_links.providers.{$provider}.issuer");

            if (! is_string($issuer) || $issuer === '') {
                throw new RuntimeException('El emisor del proveedor no está configurado.');
            }

            return $issuer;
        }

        if (! method_exists($driver, 'getClaims')) {
            throw new RuntimeException('El adaptador Microsoft no expuso los reclamos validados.');
        }

        /** @var object|null $claims */
        $claims = $driver->getClaims();
        $issuer = is_object($claims) ? ($claims->iss ?? null) : null;

        if (! is_string($issuer) || $issuer === '') {
            throw new DomainException('Microsoft no entregó un emisor de identidad válido.');
        }

        return $issuer;
    }

    private function validatedEmail(SocialiteUser $socialUser): string
    {
        $email = trim((string) $socialUser->getEmail());

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('El proveedor no entregó un correo electrónico válido para confirmar la vinculación.');
        }

        return $email;
    }
}
