<?php

namespace Tests\Feature;

use App\ExternalIdentityProviderService;
use DomainException;
use Tests\CatalogTestCase;

class ExternalIdentityProviderServiceTest extends CatalogTestCase
{
    public function test_a_provider_must_be_explicitly_enabled_before_its_configuration_is_usable(): void
    {
        config()->set('services.google', [
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect' => 'https://api.example.test/callback',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Este proveedor todavía no está habilitado.');

        app(ExternalIdentityProviderService::class)->assertProviderReady('google');
    }

    public function test_an_enabled_provider_requires_a_complete_https_callback_configuration(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        config()->set('services.google', [
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect' => 'http://api.example.test/callback',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('La URL de retorno del proveedor debe usar HTTPS.');

        app(ExternalIdentityProviderService::class)->assertProviderReady('google');
    }

    public function test_apple_accepts_a_server_private_key_configuration_without_a_static_secret(): void
    {
        config()->set('identity_links.providers.apple.enabled', true);
        config()->set('services.apple', [
            'client_id' => 'cl.mateoapp.web',
            'client_secret' => null,
            'redirect' => 'https://api.example.test/callback',
            'team_id' => 'TEAMID',
            'key_id' => 'KEYID',
            'private_key' => '/private/keys/apple-auth-key.p8',
        ]);

        app(ExternalIdentityProviderService::class)->assertProviderReady('apple');
    }
}
