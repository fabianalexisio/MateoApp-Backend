<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Tests\CatalogTestCase;

class CatalogBrowserSecurityTest extends CatalogTestCase
{
    public function test_catalog_allows_the_console_origin_with_credentialed_cors(): void
    {
        $this->withHeaders([
            'Origin' => 'https://mateoapp.cl',
            'Accept' => 'application/json',
        ])->get('/api/v1/catalog/csrf')
            ->assertOk()
            ->assertJsonStructure(['csrf_token'])
            ->assertHeader('Access-Control-Allow-Origin', 'https://mateoapp.cl')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    public function test_catalog_preflight_allows_only_the_headers_used_by_the_console(): void
    {
        $this->call('OPTIONS', '/api/v1/catalog/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://mateoapp.cl',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type, x-csrf-token',
        ])->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://mateoapp.cl')
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
    }

    public function test_catalog_does_not_grant_cors_access_to_an_unapproved_origin(): void
    {
        $this->withHeaders([
            'Origin' => 'https://untrusted.example',
            'Accept' => 'application/json',
        ])->get('/api/v1/catalog/csrf')
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://mateoapp.cl')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    public function test_csrf_middleware_rejects_a_tokenless_mutation_outside_the_test_runtime(): void
    {
        $session = $this->app['session']->driver();
        $session->start();

        $middleware = new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        };

        $tokenlessRequest = Request::create('/api/v1/catalog/login', 'POST');
        $tokenlessRequest->setLaravelSession($session);

        $this->expectException(TokenMismatchException::class);

        $middleware->handle($tokenlessRequest, fn () => response()->noContent());
    }

    public function test_csrf_middleware_allows_a_mutation_with_the_session_token(): void
    {
        $session = $this->app['session']->driver();
        $session->start();

        $middleware = new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        };

        $request = Request::create('/api/v1/catalog/login', 'POST', [], [], [], [
            'HTTP_X_CSRF_TOKEN' => $session->token(),
        ]);
        $request->setLaravelSession($session);

        $response = $middleware->handle($request, fn () => response()->noContent());

        self::assertSame(204, $response->getStatusCode());
    }
}
