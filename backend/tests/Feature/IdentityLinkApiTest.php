<?php

namespace Tests\Feature;

use App\ExternalIdentityLinkService;
use App\ExternalIdentityProviderService;
use App\Http\Controllers\Api\V1\Catalog\IdentityProviderCallbackController;
use App\Models\User;
use App\Models\UserAuthIdentity;
use App\Models\UserIdentityLinkAttempt;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use RuntimeException;
use Tests\CatalogTestCase;

class IdentityLinkApiTest extends CatalogTestCase
{
    public function test_an_active_user_can_only_view_their_safe_identity_summary(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        config()->set('identity_links.providers.microsoft.enabled', true);
        $firstUser = User::factory()->create()->refresh();
        $secondUser = User::factory()->create()->refresh();
        $identity = UserAuthIdentity::factory()->for($firstUser)->create([
            'subject_encrypted' => 'provider-subject-hidden-from-api',
            'subject_fingerprint' => hash_hmac('sha256', 'provider-subject-hidden-from-api', (string) config('app.key')),
            'email_encrypted' => 'owner@example.test',
        ]);
        UserAuthIdentity::factory()->for($secondUser)->create();
        $attempt = UserIdentityLinkAttempt::factory()->for($firstUser)->create();

        $this->getJson('/api/v1/catalog/me/auth-identities')->assertUnauthorized();

        $this->actingAs($firstUser)
            ->getJson('/api/v1/catalog/me/auth-identities')
            ->assertOk()
            ->assertJsonPath('data.identities.0.uuid', $identity->uuid)
            ->assertJsonPath('data.identities.0.email', 'owner@example.test')
            ->assertJsonPath('data.link_attempts.0.uuid', $attempt->uuid)
            ->assertJsonPath('data.enabled_providers', ['google', 'microsoft'])
            ->assertJsonMissing([
                'subject_encrypted' => 'provider-subject-hidden-from-api',
                'state_hash' => $attempt->state_hash,
            ]);
    }

    public function test_a_disabled_provider_cannot_start_an_attempt(): void
    {
        $user = User::factory()->create()->refresh();

        $this->actingAs($user)
            ->postJson('/api/v1/catalog/me/auth-identities/link-attempts', ['provider' => 'google'])
            ->assertConflict()
            ->assertJsonPath('message', 'Este proveedor todavía no está habilitado.');

        $this->assertDatabaseCount('user_identity_link_attempts', 0);
    }

    public function test_a_disabled_user_cannot_access_external_identity_routes(): void
    {
        $user = User::factory()->create(['status' => 'disabled'])->refresh();

        $this->actingAs($user)
            ->getJson('/api/v1/catalog/me/auth-identities')
            ->assertForbidden();
    }

    public function test_the_legacy_json_attempt_endpoint_cannot_create_an_orphaned_attempt(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        $user = User::factory()->create()->refresh();

        $this->actingAs($user)
            ->postJson('/api/v1/catalog/me/auth-identities/link-attempts', ['provider' => 'google'])
            ->assertConflict()
            ->assertJsonPath('message', 'La vinculación debe iniciarse desde la redirección segura del proveedor.');

        $this->assertDatabaseCount('user_identity_link_attempts', 0);
    }

    public function test_an_enabled_provider_without_oauth_configuration_cannot_start_a_browser_redirect(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        $user = User::factory()->create()->refresh();

        $this->actingAs($user)
            ->getJson('/api/v1/catalog/me/auth-identities/google/redirect')
            ->assertConflict()
            ->assertJsonPath('message', 'Este proveedor todavía no está listo para usarse.');

        $this->assertDatabaseCount('user_identity_link_attempts', 0);
    }

    public function test_a_configured_google_provider_starts_a_browser_redirect_with_the_same_state_as_the_attempt(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        config()->set('services.google', [
            'client_id' => 'google-client-id',
            'client_secret' => 'google-client-secret',
            'redirect' => 'https://api.example.test/api/v1/catalog/auth-identities/google/callback',
        ]);
        $user = User::factory()->create()->refresh();

        $response = $this->actingAs($user)
            ->get('/api/v1/catalog/me/auth-identities/google/redirect')
            ->assertRedirect();

        $location = (string) $response->headers->get('Location');
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        self::assertStringContainsString('accounts.google.com', $location);
        self::assertArrayHasKey('state', $query);
        self::assertNull(session('state'));
        $this->assertDatabaseHas('user_identity_link_attempts', [
            'user_id' => $user->id,
            'state_hash' => hash_hmac('sha256', $query['state'], (string) config('app.key')),
            'status' => 'pending',
        ]);
    }

    public function test_an_unconfigured_provider_callback_returns_only_a_fixed_safe_frontend_result(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');

        $this->get('/api/v1/catalog/auth-identities/google/callback?state=state-that-does-not-exist')
            ->assertRedirect('https://frontend.example/inicio/identity-link-return.html?identity-link=failed')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_a_provider_callback_still_returns_the_safe_relay_when_failure_cleanup_fails(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');

        $provider = \Mockery::mock(ExternalIdentityProviderService::class);
        $provider->shouldReceive('resolveCallback')
            ->once()
            ->with('microsoft')
            ->andThrow(new RuntimeException('Upstream response must not reach the browser.'));
        $this->app->instance(ExternalIdentityProviderService::class, $provider);

        $identityLinks = \Mockery::mock(ExternalIdentityLinkService::class);
        $identityLinks->shouldReceive('failByState')
            ->once()
            ->with('microsoft', 'safe-state', \Mockery::type('string'), 'provider_exchange')
            ->andThrow(new RuntimeException('Cleanup failure must not prevent the relay.'));
        $this->app->instance(ExternalIdentityLinkService::class, $identityLinks);

        $this->get('/api/v1/catalog/auth-identities/microsoft/callback?state=safe-state')
            ->assertRedirect('https://frontend.example/inicio/identity-link-return.html?identity-link=failed')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_guzzle_eight_provider_failure_is_redirected_without_a_diagnostic_error(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');

        $provider = \Mockery::mock(ExternalIdentityProviderService::class);
        $provider->shouldReceive('resolveCallback')
            ->once()
            ->with('microsoft')
            ->andThrow(new ClientException(
                'OAuth response must not reach the browser.',
                new GuzzleRequest('POST', 'https://login.example.test/token'),
                new GuzzleResponse(401, [], '{"error":"invalid_client","error_codes":[7000215]}'),
            ));
        $this->app->instance(ExternalIdentityProviderService::class, $provider);

        $identityLinks = \Mockery::mock(ExternalIdentityLinkService::class);
        $identityLinks->shouldReceive('failByState')
            ->once()
            ->with('microsoft', 'safe-state', \Mockery::type('string'), 'provider_exchange');
        $this->app->instance(ExternalIdentityLinkService::class, $identityLinks);

        $this->get('/api/v1/catalog/auth-identities/microsoft/callback?state=safe-state')
            ->assertRedirect('https://frontend.example/inicio/identity-link-return.html?identity-link=failed')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_an_exception_that_escapes_the_provider_callback_is_redirected_to_the_safe_relay(): void
    {
        config()->set('app.frontend_url', 'https://frontend.example/inicio/');

        $controller = \Mockery::mock(IdentityProviderCallbackController::class);
        $controller->shouldReceive('__invoke')
            ->once()
            ->andThrow(new RuntimeException('Callback details must not reach the browser.'));
        $this->app->instance(IdentityProviderCallbackController::class, $controller);

        $this->get('/api/v1/catalog/auth-identities/microsoft/callback?code=one-time-code')
            ->assertRedirect('https://frontend.example/inicio/identity-link-return.html?identity-link=failed')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_a_user_cannot_cancel_another_users_attempt(): void
    {
        $owner = User::factory()->create()->refresh();
        $otherUser = User::factory()->create()->refresh();
        $attempt = UserIdentityLinkAttempt::factory()->for($owner)->create();

        $this->actingAs($otherUser)
            ->deleteJson("/api/v1/catalog/me/auth-identities/link-attempts/{$attempt->uuid}")
            ->assertNotFound();
    }

    public function test_an_owner_can_cancel_their_pending_attempt(): void
    {
        $user = User::factory()->create()->refresh();
        $attempt = UserIdentityLinkAttempt::factory()->for($user)->create();

        $this->actingAs($user)
            ->deleteJson("/api/v1/catalog/me/auth-identities/link-attempts/{$attempt->uuid}")
            ->assertOk()
            ->assertJsonPath('data.uuid', $attempt->uuid)
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('user_identity_link_attempts', [
            'id' => $attempt->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_an_owner_can_revoke_their_identity_after_reauthenticating(): void
    {
        $user = User::factory()->create()->refresh();
        $identity = UserAuthIdentity::factory()->for($user)->create();

        $this->actingAs($user)
            ->deleteJson("/api/v1/catalog/me/auth-identities/{$identity->uuid}", [
                'current_password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.uuid', $identity->uuid);

        self::assertNotNull($identity->fresh()->revoked_at);
        $this->actingAs($user)
            ->getJson('/api/v1/catalog/me/auth-identities')
            ->assertOk()
            ->assertJsonCount(0, 'data.identities');
        $this->assertDatabaseHas('audit_events', [
            'action' => 'auth.identity_link_revoked',
            'actor_user_id' => $user->id,
            'target_id' => $identity->uuid,
        ]);
    }

    public function test_an_identity_cannot_be_revoked_with_an_incorrect_password(): void
    {
        $user = User::factory()->create()->refresh();
        $identity = UserAuthIdentity::factory()->for($user)->create();

        $this->actingAs($user)
            ->deleteJson("/api/v1/catalog/me/auth-identities/{$identity->uuid}", [
                'current_password' => 'incorrecta',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        self::assertNull($identity->fresh()->revoked_at);
    }

    public function test_a_user_cannot_revoke_another_users_identity(): void
    {
        $owner = User::factory()->create()->refresh();
        $otherUser = User::factory()->create()->refresh();
        $identity = UserAuthIdentity::factory()->for($owner)->create();

        $this->actingAs($otherUser)
            ->deleteJson("/api/v1/catalog/me/auth-identities/{$identity->uuid}", [
                'current_password' => 'password',
            ])
            ->assertNotFound();

        self::assertNull($identity->fresh()->revoked_at);
    }

    public function test_an_unknown_provider_is_rejected_by_validation(): void
    {
        $user = User::factory()->create()->refresh();

        $this->actingAs($user)
            ->postJson('/api/v1/catalog/me/auth-identities/link-attempts', ['provider' => 'untrusted-provider'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('provider');
    }

    public function test_an_identity_link_attempt_rejects_unexpected_input(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        $user = User::factory()->create()->refresh();

        $this->actingAs($user)
            ->postJson('/api/v1/catalog/me/auth-identities/link-attempts', [
                'provider' => 'google',
                'user_id' => 999,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');

        $this->assertDatabaseCount('user_identity_link_attempts', 0);
    }

    public function test_a_user_cannot_confirm_another_users_link_attempt(): void
    {
        $owner = User::factory()->create()->refresh();
        $otherUser = User::factory()->create()->refresh();
        $attempt = UserIdentityLinkAttempt::factory()->for($owner)->create(['status' => 'returned']);

        $this->actingAs($otherUser)
            ->postJson("/api/v1/catalog/me/auth-identities/link-attempts/{$attempt->uuid}/confirm", ['code' => '12345678'])
            ->assertNotFound();
    }

    public function test_an_identity_confirmation_requires_an_eight_digit_code_and_no_extra_fields(): void
    {
        $user = User::factory()->create()->refresh();
        $attempt = UserIdentityLinkAttempt::factory()->for($user)->create(['status' => 'returned']);

        $this->actingAs($user)
            ->postJson("/api/v1/catalog/me/auth-identities/link-attempts/{$attempt->uuid}/confirm", [
                'code' => 'invalid',
                'unexpected' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code', 'unexpected']);
    }
}
