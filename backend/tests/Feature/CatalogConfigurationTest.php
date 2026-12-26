<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\CatalogTestCase;

class CatalogConfigurationTest extends CatalogTestCase
{
    public function test_verification_detects_the_missing_school_database_uniqueness_constraint(): void
    {
        Schema::table('school_databases', function (Blueprint $table): void {
            $table->dropUnique('school_databases_database_name_unique');
        });

        $this->artisan('catalog:verify', ['--expected-database' => ':memory:'])
            ->expectsOutputToContain('Falta la restricción única de school_databases.database_name')
            ->assertFailed();
    }

    public function test_database_details_are_not_returned_and_aliases_cannot_be_reused(): void
    {
        $admin = $this->platformAdmin();
        $first = School::factory()->create();
        $second = School::factory()->create();
        $this->actingAs($admin);

        $payload = ['database_name' => 'private_school_one'];
        $this->putJson("/api/v1/catalog/schools/{$first->uuid}/databases/gestion", $payload)
            ->assertOk()
            ->assertDontSee('private_school_one');

        $this->getJson("/api/v1/catalog/schools/{$first->uuid}/configuration")
            ->assertOk()
            ->assertDontSee('private_school_one')
            ->assertDontSee('school_one_gestion');

        $this->putJson("/api/v1/catalog/schools/{$second->uuid}/databases/gestion", $payload)
            ->assertUnprocessable();

        $this->putJson("/api/v1/catalog/schools/{$second->uuid}/databases/lcd", $payload)
            ->assertUnprocessable();

        $this->assertDatabaseCount('school_databases', 1);
    }

    public function test_memberships_remain_scoped_to_their_school(): void
    {
        $admin = $this->platformAdmin();
        $user = User::factory()->create();
        $first = School::factory()->create();
        $second = School::factory()->create();
        $this->actingAs($admin);

        $this->putJson("/api/v1/catalog/schools/{$first->uuid}/memberships/{$user->uuid}", [
            'status' => 'active', 'roles' => ['teacher'],
        ])->assertOk();

        $this->getJson("/api/v1/catalog/schools/{$first->uuid}/memberships")
            ->assertOk()->assertSee($user->uuid);
        $this->getJson("/api/v1/catalog/schools/{$second->uuid}/memberships")
            ->assertOk()->assertDontSee($user->uuid);

        self::assertSame(1, DB::table('school_memberships')->where('school_id', $first->id)->count());
        self::assertSame(0, DB::table('school_memberships')->where('school_id', $second->id)->count());
    }

    public function test_school_leadership_and_management_roles_are_scoped_and_audited(): void
    {
        $admin = $this->platformAdmin();
        $user = User::factory()->create();
        $first = School::factory()->create();
        $second = School::factory()->create();
        $roles = ['school_leadership', 'school_management', 'teacher'];
        $url = "/api/v1/catalog/schools/{$first->uuid}/memberships/{$user->uuid}";

        $this->putJson($url, ['status' => 'active', 'roles' => $roles])->assertUnauthorized();
        $this->actingAs($admin)->putJson($url, ['status' => 'active', 'roles' => $roles])
            ->assertOk()->assertJsonPath('data.roles', $roles);
        $response = $this->getJson("/api/v1/catalog/schools/{$first->uuid}/memberships")
            ->assertOk()->assertJsonFragment(['user_uuid' => $user->uuid]);
        self::assertEqualsCanonicalizing($roles, $response->json('data.0.roles'));
        $this->getJson("/api/v1/catalog/schools/{$second->uuid}/memberships")
            ->assertOk()->assertDontSee($user->uuid);
        $this->assertDatabaseHas('audit_events', ['school_id' => $first->id, 'actor_user_id' => $admin->id, 'action' => 'school.membership_changed']);

        $this->actingAs($user)->getJson("/api/v1/catalog/schools/{$first->uuid}/configuration")->assertForbidden();
        $this->getJson("/api/v1/catalog/schools/{$second->uuid}/configuration")->assertForbidden();
    }

    public function test_membership_accepts_all_known_roles_but_rejects_unknown_or_duplicate_roles(): void
    {
        $school = School::factory()->create();
        $user = User::factory()->create();
        $url = "/api/v1/catalog/schools/{$school->uuid}/memberships/{$user->uuid}";
        $this->actingAs($this->platformAdmin());
        $roles = ['school_admin', 'school_leadership', 'school_management', 'teacher', 'staff', 'asipro', 'guardian', 'student', 'health_records', 'pie_health_records', 'enrollment_declarations'];
        $this->putJson($url, ['status' => 'active', 'roles' => $roles])->assertOk();
        $this->putJson($url, ['status' => 'active', 'roles' => ['school_leadership', 'school_leadership']])->assertUnprocessable();
        $this->putJson($url, ['status' => 'active', 'roles' => ['unknown_role']])->assertUnprocessable();
        $this->assertDatabaseCount('school_membership_roles', 11);
    }

    public function test_module_changes_are_scoped_and_audited(): void
    {
        $admin = $this->platformAdmin();
        $first = School::factory()->create();
        $second = School::factory()->create();
        $this->actingAs($admin);

        $moduleId = DB::table('platform_modules')->insertGetId([
            'module_key' => 'messaging',
            'name' => 'Mensajes',
            'category' => 'communications',
            'description' => 'Mensajes de prueba.',
            'current_version' => '0.1.0',
            'status' => 'available',
            'required_permissions' => json_encode([]),
            'configuration_schema' => json_encode(['properties' => []]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson("/api/v1/catalog/schools/{$first->uuid}/modules/messaging", [
            'is_enabled' => true,
        ])->assertOk()->assertJsonPath('data.is_enabled', true);

        $this->getJson("/api/v1/catalog/schools/{$second->uuid}/configuration")
            ->assertOk()->assertJsonCount(0, 'data.modules');

        $this->assertDatabaseHas('audit_events', [
            'action' => 'school.plugin_installed',
            'school_id' => $first->id,
            'actor_user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('school_modules', [
            'school_id' => $first->id,
            'module_key' => 'messaging',
            'platform_module_id' => $moduleId,
            'is_enabled' => true,
        ]);
    }

    public function test_school_configuration_does_not_expose_plugin_values(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        $moduleId = DB::table('platform_modules')->insertGetId([
            'module_key' => 'messaging',
            'name' => 'Mensajes',
            'category' => 'communications',
            'description' => 'Mensajes de prueba.',
            'current_version' => '0.1.0',
            'status' => 'available',
            'required_permissions' => json_encode([]),
            'configuration_schema' => json_encode(['properties' => []]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('school_modules')->insert([
            'school_id' => $school->id,
            'module_key' => 'messaging',
            'platform_module_id' => $moduleId,
            'is_enabled' => true,
            'status' => 'enabled',
            'configuration' => json_encode(['private_recipient' => 'no-exponer@example.test']),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson("/api/v1/catalog/schools/{$school->uuid}/configuration")
            ->assertOk()
            ->assertJsonPath('data.modules.0.module_key', 'messaging')
            ->assertJsonMissingPath('data.modules.0.configuration')
            ->assertDontSee('no-exponer@example.test');
    }
}
