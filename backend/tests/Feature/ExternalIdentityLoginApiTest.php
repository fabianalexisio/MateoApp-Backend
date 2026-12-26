<?php

namespace Tests\Feature;

use App\ExternalIdentityLoginService;
use App\ExternalIdentityProviderService;
use App\Models\User;
use App\Models\UserAuthIdentity;
use Tests\CatalogTestCase;

class ExternalIdentityLoginApiTest extends CatalogTestCase
{
    public function test_only_enabled_and_configured_external_providers_are_listed_for_login(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        config()->set('identity_links.providers.microsoft.enabled', true);
        config()->set('services.google', $this->providerConfiguration('google'));

        $this->getJson('/api/v1/catalog/auth/login/providers')
            ->assertOk()
            ->assertJsonPath('data.providers', ['google']);
    }

    public function test_an_enabled_configured_provider_starts_an_isolated_external_login_attempt(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        config()->set('services.google', $this->providerConfiguration('google'));

        $response = $this->get('/api/v1/catalog/auth/login/google/redirect')->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        self::assertStringContainsString('accounts.google.com', $location);
        self::assertStringStartsWith('login.', (string) ($query['state'] ?? ''));
        $this->assertDatabaseHas('external_identity_login_attempts', [
            'provider' => 'google',
            'state_hash' => hash_hmac('sha256', $query['state'], (string) config('app.key')),
            'status' => 'pending',
        ]);
    }

    public function test_an_unavailable_external_provider_returns_the_safe_failure_relay(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');

        $this->get('/api/v1/catalog/auth/login/google/redirect')
            ->assertRedirect('https://frontend.example/inicio/external-login-return.html?external-login=failed');

        $this->assertDatabaseCount('external_identity_login_attempts', 0);
    }

    public function test_an_external_login_only_authenticates_a_previously_linked_active_identity(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');
        $user = User::factory()->create()->refresh();
        $subject = 'google-subject-for-login';
        UserAuthIdentity::factory()->for($user)->create([
            'provider' => 'google',
            'issuer' => 'https://accounts.google.com',
            'subject_encrypted' => $subject,
            'subject_fingerprint' => hash_hmac('sha256', $subject, (string) config('app.key')),
        ]);

        $loginStart = app(ExternalIdentityLoginService::class)->start('google', '127.0.0.1');
        $provider = \Mockery::mock(ExternalIdentityProviderService::class);
        $provider->shouldReceive('resolveCallback')
            ->once()
            ->with('google')
            ->andReturn([
                'issuer' => 'https://accounts.google.com',
                'subject' => $subject,
                'email' => 'not-used-for-login@example.test',
            ]);
        $this->app->instance(ExternalIdentityProviderService::class, $provider);

        $this->get('/api/v1/catalog/auth-identities/google/callback?state='.urlencode($loginStart['state']))
            ->assertRedirect('https://frontend.example/inicio/external-login-return.html?external-login=success');

        $this->getJson('/api/v1/catalog/me')
            ->assertOk()
            ->assertJsonPath('data.uuid', $user->uuid);
        $this->assertDatabaseHas('external_identity_login_attempts', [
            'id' => $loginStart['attempt']->id,
            'user_id' => $user->id,
            'status' => 'authenticated',
        ]);
    }

    public function test_a_revoked_external_identity_cannot_create_a_session(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');
        $user = User::factory()->create()->refresh();
        $subject = 'revoked-google-subject';
        UserAuthIdentity::factory()->for($user)->create([
            'provider' => 'google',
            'issuer' => 'https://accounts.google.com',
            'subject_encrypted' => $subject,
            'subject_fingerprint' => hash_hmac('sha256', $subject, (string) config('app.key')),
            'revoked_at' => now(),
        ]);

        $loginStart = app(ExternalIdentityLoginService::class)->start('google', '127.0.0.1');
        $provider = \Mockery::mock(ExternalIdentityProviderService::class);
        $provider->shouldReceive('resolveCallback')
            ->once()
            ->with('google')
            ->andReturn([
                'issuer' => 'https://accounts.google.com',
                'subject' => $subject,
                'email' => 'not-used-for-login@example.test',
            ]);
        $this->app->instance(ExternalIdentityProviderService::class, $provider);

        $this->get('/api/v1/catalog/auth-identities/google/callback?state='.urlencode($loginStart['state']))
            ->assertRedirect('https://frontend.example/inicio/external-login-return.html?external-login=failed');

        $this->getJson('/api/v1/catalog/me')->assertUnauthorized();
        $this->assertDatabaseHas('external_identity_login_attempts', [
            'id' => $loginStart['attempt']->id,
            'status' => 'failed',
        ]);
    }

    /** @return array{client_id: string, client_secret: string, redirect: string} */
    private function providerConfiguration(string $provider): array
    {
        return [
            'client_id' => "{$provider}-client-id",
            'client_secret' => "{$provider}-client-secret",
            'redirect' => "https://api.example.test/api/v1/catalog/auth-identities/{$provider}/callback",
        ];
    }
}
