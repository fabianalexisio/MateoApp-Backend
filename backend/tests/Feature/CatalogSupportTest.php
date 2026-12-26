<?php

namespace Tests\Feature;

use App\Models\School;
use Illuminate\Support\Facades\DB;
use Tests\CatalogTestCase;

class CatalogSupportTest extends CatalogTestCase
{
    public function test_support_sessions_are_read_only_time_limited_and_audited(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        $this->actingAs($admin);

        $this->postJson('/api/v1/catalog/support-sessions', [
            'school_uuid' => $school->uuid,
            'reason' => 'Revisar configuración inicial del colegio',
            'access_mode' => 'write',
        ])->assertUnprocessable();

        $response = $this->postJson('/api/v1/catalog/support-sessions', [
            'school_uuid' => $school->uuid,
            'reason' => 'Revisar configuración inicial del colegio',
        ])->assertCreated()->assertJsonPath('data.access_mode', 'read');

        $sessionId = $response->json('data.id');
        $this->assertDatabaseHas('support_sessions', ['id' => $sessionId, 'access_mode' => 'read']);
        $this->assertDatabaseHas('audit_events', ['action' => 'support.session_started', 'support_session_id' => $sessionId]);

        $this->postJson("/api/v1/catalog/support-sessions/{$sessionId}/end")->assertOk();
        $this->postJson("/api/v1/catalog/support-sessions/{$sessionId}/end")->assertUnprocessable();
        self::assertNotNull(DB::table('support_sessions')->where('id', $sessionId)->value('ended_at'));
        $this->assertDatabaseHas('audit_events', ['action' => 'support.session_ended', 'support_session_id' => $sessionId]);
        self::assertSame(1, DB::table('audit_events')->where('action', 'support.session_ended')->count());
    }
}
