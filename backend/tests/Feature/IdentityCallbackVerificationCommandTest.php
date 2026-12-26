<?php

namespace Tests\Feature;

use Tests\CatalogTestCase;

class IdentityCallbackVerificationCommandTest extends CatalogTestCase
{
    public function test_it_accepts_an_intentionally_disabled_provider_without_requiring_secrets(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');
        config()->set('identity_links.providers.microsoft.enabled', false);

        $this->artisan('catalog:verify-identity-callbacks', ['--provider' => 'microsoft'])
            ->expectsOutputToContain('Microsoft: deshabilitado intencionalmente.')
            ->assertSuccessful();
    }

    public function test_it_requires_complete_https_configuration_for_an_enabled_provider(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');
        config()->set('identity_links.providers.microsoft.enabled', true);
        config()->set('services.microsoft', [
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect' => 'https://api.example/api/v1/catalog/auth-identities/google/callback',
        ]);

        $this->artisan('catalog:verify-identity-callbacks', ['--provider' => 'microsoft'])
            ->expectsOutputToContain('Microsoft: falta una configuración HTTPS válida. No se imprimieron secretos.')
            ->assertFailed();
    }

    public function test_it_verifies_an_enabled_microsoft_callback_without_contacting_microsoft(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');
        config()->set('identity_links.providers.microsoft.enabled', true);
        config()->set('services.microsoft', [
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect' => 'https://api.example/api/v1/catalog/auth-identities/microsoft/callback',
        ]);

        $this->artisan('catalog:verify-identity-callbacks', ['--provider' => 'microsoft'])
            ->expectsOutputToContain('Relé seguro: listo.')
            ->expectsOutputToContain('Ruta de callback: lista.')
            ->expectsOutputToContain('Microsoft: habilitado y configurado.')
            ->assertSuccessful();
    }
}
