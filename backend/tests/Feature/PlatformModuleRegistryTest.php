<?php

namespace Tests\Feature;

use App\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\CatalogTestCase;

class PlatformModuleRegistryTest extends CatalogTestCase
{
    public function test_documents_becomes_installable_with_audit_and_no_automatic_school_activation(): void
    {
        $directory = $this->registerModule('directory', 'available');
        $documents = $this->registerModule('documents', 'planned');
        DB::table('platform_module_dependencies')->insert(['platform_module_id' => $documents, 'required_module_id' => $directory]);
        $migration = require database_path('migrations/2026_12_10_130428_make_documents_plugin_experimental.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseHas('platform_modules', ['module_key' => 'documents', 'status' => 'experimental']);
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.plugin_experimental', 'target_id' => 'documents']);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('school_modules', 0);

        $school = School::factory()->create();
        $this->actingAs($this->platformAdmin());
        $url = "/api/v1/catalog/schools/{$school->uuid}/modules/";
        $this->putJson($url.'documents', ['is_enabled' => true])->assertStatus(409);
        $this->putJson($url.'directory', ['is_enabled' => true])->assertOk();
        $this->putJson($url.'documents', ['is_enabled' => true])->assertOk();
    }

    public function test_documents_requires_its_directory_dependency(): void
    {
        $this->registerModule('directory', 'available');
        $this->registerModule('documents', 'planned');
        $migration = require database_path('migrations/2026_12_10_130428_make_documents_plugin_experimental.php');
        try {
            $migration->up();
            self::fail('Debe detenerse si falta la dependencia.');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('platform_modules', ['module_key' => 'documents', 'status' => 'planned']);
            $this->assertDatabaseCount('audit_events', 0);
        }
    }

    public function test_documents_change_is_rolled_back_if_audit_fails(): void
    {
        $directory = $this->registerModule('directory', 'available');
        $documents = $this->registerModule('documents', 'planned');
        DB::table('platform_module_dependencies')->insert(['platform_module_id' => $documents, 'required_module_id' => $directory]);
        $migration = require database_path('migrations/2026_12_10_130428_make_documents_plugin_experimental.php');
        DB::statement('DROP TABLE audit_events');
        try {
            $migration->up();
            self::fail('El cambio debe revertirse si falla su auditoría.');
        } catch (QueryException) {
            $this->assertDatabaseHas('platform_modules', ['module_key' => 'documents', 'status' => 'planned']);
        }
    }

    public function test_school_users_availability_is_audited_without_enabling_a_school(): void
    {
        $directory = $this->registerModule('directory', 'available');
        $users = $this->registerModule('school-users', 'planned');
        DB::table('platform_module_dependencies')->insert(['platform_module_id' => $users, 'required_module_id' => $directory]);
        $migration = require database_path('migrations/2026_11_11_161043_make_school_users_plugin_available.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseHas('platform_modules', ['module_key' => 'school-users', 'status' => 'available']);
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.plugin_available', 'target_id' => 'school-users']);
        $this->assertDatabaseCount('school_modules', 0);
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_school_users_availability_requires_its_directory_dependency(): void
    {
        $this->registerModule('directory', 'available');
        $this->registerModule('school-users', 'planned');
        $migration = require database_path('migrations/2026_11_11_161043_make_school_users_plugin_available.php');
        try {
            $migration->up();
            self::fail('Debe detenerse si falta la dependencia.');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('platform_modules', ['module_key' => 'school-users', 'status' => 'planned']);
            $this->assertDatabaseCount('audit_events', 0);
        }
    }

    public function test_school_users_availability_rolls_back_if_audit_fails(): void
    {
        $directory = $this->registerModule('directory', 'available');
        $users = $this->registerModule('school-users', 'planned');
        DB::table('platform_module_dependencies')->insert(['platform_module_id' => $users, 'required_module_id' => $directory]);
        $migration = require database_path('migrations/2026_11_11_161043_make_school_users_plugin_available.php');
        DB::statement('DROP TABLE audit_events');
        try {
            $migration->up();
            self::fail('El cambio debe revertirse si falla su auditoría.');
        } catch (QueryException) {
            $this->assertDatabaseHas('platform_modules', ['module_key' => 'school-users', 'status' => 'planned']);
        }
    }

    public function test_directory_availability_is_audited_and_does_not_activate_a_school(): void
    {
        $this->registerModule('directory', 'planned');
        $migration = require database_path('migrations/2026_11_08_150801_make_directory_available.php');

        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('platform_modules', ['module_key' => 'directory', 'status' => 'available']);
        $this->assertDatabaseCount('school_modules', 0);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.plugin_available', 'target_id' => 'directory']);
    }

    public function test_directory_availability_is_rolled_back_if_the_audit_fails(): void
    {
        $this->registerModule('directory', 'planned');
        $migration = require database_path('migrations/2026_11_08_150801_make_directory_available.php');
        DB::statement('DROP TABLE audit_events');

        try {
            $migration->up();
            self::fail('El cambio debe fallar si no se puede registrar su auditoría.');
        } catch (QueryException) {
            $this->assertDatabaseHas('platform_modules', ['module_key' => 'directory', 'status' => 'planned']);
        }
    }

    public function test_directory_availability_does_not_silently_activate_an_existing_installation(): void
    {
        $moduleId = $this->registerModule('directory', 'planned');
        $school = School::factory()->create();
        DB::table('school_modules')->insert([
            'school_id' => $school->id, 'module_key' => 'directory', 'platform_module_id' => $moduleId,
            'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_11_08_150801_make_directory_available.php');

        try {
            $migration->up();
            self::fail('El cambio debe detenerse ante instalaciones existentes habilitadas.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('instalaciones activas', $exception->getMessage());
            $this->assertDatabaseHas('platform_modules', ['module_key' => 'directory', 'status' => 'planned']);
            $this->assertDatabaseCount('audit_events', 0);
        }
    }

    public function test_school_users_registration_is_idempotent_and_keeps_the_plugin_planned(): void
    {
        $directoryId = $this->registerModule('directory', 'planned');
        $migration = require database_path('migrations/2026_11_08_120000_register_school_users_plugin.php');

        $migration->up();
        $migration->up();

        $users = DB::table('platform_modules')->where('module_key', 'school-users')->get();
        self::assertCount(1, $users);
        self::assertSame('planned', $users[0]->status);
        self::assertSame(1, DB::table('platform_module_dependencies')
            ->where('platform_module_id', $users[0]->id)->where('required_module_id', $directoryId)->count());
        self::assertSame(0, DB::table('school_modules')->count());
    }

    public function test_only_a_platform_administrator_can_read_the_internal_plugin_catalog(): void
    {
        $this->getJson('/api/v1/catalog/platform-modules')->assertUnauthorized();

        $this->actingAs($this->platformAdmin())
            ->getJson('/api/v1/catalog/platform-modules')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_an_unregistered_or_planned_plugin_cannot_be_enabled(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        $this->actingAs($admin);

        $this->putJson("/api/v1/catalog/schools/{$school->uuid}/modules/not-registered", [
            'is_enabled' => true,
        ])->assertNotFound();

        $this->registerModule('documents', 'planned');

        $this->putJson("/api/v1/catalog/schools/{$school->uuid}/modules/documents", [
            'is_enabled' => true,
        ])->assertStatus(409);

        $this->assertDatabaseCount('school_modules', 0);
    }

    public function test_dependencies_are_enforced_and_each_change_is_audited_per_school(): void
    {
        $admin = $this->platformAdmin();
        $first = School::factory()->create();
        $second = School::factory()->create();
        $directoryId = $this->registerModule('directory', 'available');
        $documentsId = $this->registerModule('documents', 'available');
        DB::table('platform_module_dependencies')->insert([
            'platform_module_id' => $documentsId,
            'required_module_id' => $directoryId,
            'min_version' => null,
        ]);
        $this->actingAs($admin);

        $this->putJson("/api/v1/catalog/schools/{$first->uuid}/modules/documents", [
            'is_enabled' => true,
        ])->assertStatus(409)->assertJsonPath('message', 'Faltan plugins requeridos: directory.');

        $this->putJson("/api/v1/catalog/schools/{$first->uuid}/modules/directory", [
            'is_enabled' => true,
        ])->assertOk();
        $this->putJson("/api/v1/catalog/schools/{$first->uuid}/modules/documents", [
            'is_enabled' => true,
        ])->assertOk();

        $this->putJson("/api/v1/catalog/schools/{$first->uuid}/modules/directory", [
            'is_enabled' => false,
        ])->assertStatus(409)->assertJsonPath('message', 'No puede desactivar este plugin mientras estén activos: documents.');

        $this->getJson("/api/v1/catalog/schools/{$second->uuid}/module-installation-events")
            ->assertOk()
            ->assertJsonPath('total', 0);
        $this->getJson("/api/v1/catalog/schools/{$first->uuid}/module-installation-events")
            ->assertOk()
            ->assertJsonPath('total', 2);

        $this->assertDatabaseCount('module_installation_events', 2);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'school.plugin_installed',
            'school_id' => $first->id,
            'actor_user_id' => $admin->id,
        ]);
    }

    public function test_plugin_configuration_rejects_unknown_keys(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        $this->registerModule('directory', 'available');
        $this->actingAs($admin);

        $this->putJson("/api/v1/catalog/schools/{$school->uuid}/modules/directory", [
            'is_enabled' => true,
            'configuration' => ['unsupported' => true],
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'La configuración contiene campos no permitidos para este plugin.');
    }

    private function registerModule(string $key, string $status): int
    {
        return DB::table('platform_modules')->insertGetId([
            'module_key' => $key,
            'name' => ucfirst($key),
            'category' => 'test',
            'description' => 'Plugin de prueba.',
            'current_version' => '0.1.0',
            'status' => $status,
            'required_permissions' => json_encode([]),
            'configuration_schema' => json_encode(['properties' => []]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
