<?php

namespace Tests\Feature;

use App\Models\School;
use Illuminate\Support\Facades\DB;
use Tests\CatalogTestCase;

class CatalogSchoolsTest extends CatalogTestCase
{
    public function test_public_page_names_cannot_be_used_as_school_codes(): void
    {
        $this->actingAs($this->platformAdmin());

        foreach (['HERRAMIENTAS', 'HORAS-PIE', 'MODULOS', 'ACERCA'] as $code) {
            $this->postJson('/api/v1/catalog/schools', [
                'code' => $code,
                'slug' => strtolower($code),
                'name' => 'Colegio de Prueba',
            ])->assertUnprocessable()->assertJsonValidationErrors('code');
        }

        $this->assertDatabaseCount('schools', 0);
    }

    public function test_a_superadmin_can_create_a_school_without_reusing_a_code(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin);

        $payload = ['code' => 'COLEGIO-001', 'slug' => 'colegio-001', 'name' => 'Colegio de Prueba'];

        $this->postJson('/api/v1/catalog/schools', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');

        $this->postJson('/api/v1/catalog/schools', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('schools', 1);
        $this->assertDatabaseHas('audit_events', ['action' => 'school.created', 'actor_user_id' => $admin->id]);
    }

    public function test_school_activation_requires_two_ready_database_entries(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        $this->actingAs($admin);

        $this->patchJson("/api/v1/catalog/schools/{$school->uuid}/status", ['status' => 'active'])
            ->assertUnprocessable();

        $this->patchJson("/api/v1/catalog/schools/{$school->uuid}/status", ['status' => 'provisioning'])
            ->assertOk();

        $this->patchJson("/api/v1/catalog/schools/{$school->uuid}/status", ['status' => 'active'])
            ->assertUnprocessable();

        $this->assertDatabaseHas('schools', ['id' => $school->id, 'status' => 'provisioning']);
        self::assertSame(1, DB::table('audit_events')->where('action', 'school.status_changed')->count());
    }

    public function test_school_can_be_activated_only_after_both_databases_have_verification_dates(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create(['status' => 'provisioning']);
        $this->actingAs($admin);

        foreach (['gestion', 'lcd'] as $purpose) {
            DB::table('school_databases')->insert([
                'school_id' => $school->id,
                'purpose' => $purpose,
                'connection_key' => "{$school->id}_{$purpose}",
                'database_name' => "school_{$school->id}_{$purpose}",
                'status' => 'ready',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->patchJson("/api/v1/catalog/schools/{$school->uuid}/status", ['status' => 'active'])
            ->assertUnprocessable();

        DB::table('school_databases')->where('school_id', $school->id)->update(['last_verified_at' => now()]);

        $this->patchJson("/api/v1/catalog/schools/{$school->uuid}/status", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');
    }
}
