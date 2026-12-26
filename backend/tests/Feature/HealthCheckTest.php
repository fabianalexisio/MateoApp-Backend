<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    public function test_the_application_health_check_is_available(): void
    {
        $response = $this->get('/up');

        $response->assertStatus(200);
    }

    public function test_the_default_welcome_page_is_not_exposed(): void
    {
        $this->get('/')->assertNotFound();
    }
}
