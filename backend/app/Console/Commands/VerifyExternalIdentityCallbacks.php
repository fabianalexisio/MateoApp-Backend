<?php

namespace App\Console\Commands;

use App\ExternalIdentityCallbackRelay;
use App\ExternalIdentityLinkService;
use App\Http\Controllers\Api\V1\Catalog\IdentityProviderCallbackController;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('catalog:verify-identity-callbacks {--provider= : Proveedor específico: google, microsoft o apple}')]
#[Description('Comprueba sin llamadas externas la configuración y el relé seguro de callbacks de identidad')]
class VerifyExternalIdentityCallbacks extends Command
{
    public function handle(): int
    {
        $providerOption = $this->option('provider');
        $providers = ExternalIdentityLinkService::providers();

        if (is_string($providerOption) && $providerOption !== '') {
            if (! in_array($providerOption, $providers, true)) {
                $this->error('El proveedor indicado no existe. Use google, microsoft o apple.');

                return self::FAILURE;
            }

            $providers = [$providerOption];
        }

        if (! $this->relayIsReady() || ! $this->callbackRouteIsReady()) {
            return self::FAILURE;
        }

        foreach ($providers as $provider) {
            if (! $this->providerIsReady($provider)) {
                return self::FAILURE;
            }
        }

        $this->info('Callbacks de identidad verificados. No se realizaron llamadas a proveedores ni se modificaron datos.');

        return self::SUCCESS;
    }

    private function relayIsReady(): bool
    {
        $frontendUrl = config('app.frontend_url');

        if (! is_string($frontendUrl)
            || filter_var($frontendUrl, FILTER_VALIDATE_URL) === false
            || parse_url($frontendUrl, PHP_URL_SCHEME) !== 'https') {
            $this->error('FRONTEND_URL debe ser una URL HTTPS válida para el relé de callbacks.');

            return false;
        }

        if (! class_exists(ExternalIdentityCallbackRelay::class)) {
            $this->error('El relé seguro de callbacks no está disponible.');

            return false;
        }

        $this->line('Relé seguro: listo.');

        return true;
    }

    private function callbackRouteIsReady(): bool
    {
        /** @var Route|null $route */
        $route = app('router')->getRoutes()->getByName('catalog.auth-identities.callback');

        if ($route === null
            || $route->uri() !== 'api/v1/catalog/auth-identities/{provider}/callback'
            || ! in_array('GET', $route->methods(), true)
            || ! in_array('POST', $route->methods(), true)
            || $route->getActionName() !== IdentityProviderCallbackController::class) {
            $this->error('La ruta protegida de callback de identidad no coincide con la configuración esperada.');

            return false;
        }

        $this->line('Ruta de callback: lista.');

        return true;
    }

    private function providerIsReady(string $provider): bool
    {
        if (config("identity_links.providers.{$provider}.enabled") !== true) {
            $this->line(ucfirst($provider).': deshabilitado intencionalmente.');

            return true;
        }

        $configuration = config("services.{$provider}");
        $redirect = is_array($configuration) ? ($configuration['redirect'] ?? null) : null;

        if (! is_array($configuration)
            || ! filled($configuration['client_id'] ?? null)
            || ! filled($configuration['client_secret'] ?? null)
            || ! is_string($redirect)
            || filter_var($redirect, FILTER_VALIDATE_URL) === false
            || parse_url($redirect, PHP_URL_SCHEME) !== 'https'
            || parse_url($redirect, PHP_URL_PATH) !== "/api/v1/catalog/auth-identities/{$provider}/callback") {
            $this->error(ucfirst($provider).': falta una configuración HTTPS válida. No se imprimieron secretos.');

            return false;
        }

        $this->line(ucfirst($provider).': habilitado y configurado.');

        return true;
    }
}
