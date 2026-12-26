<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use App\SchoolDatabaseResolver;
use App\SchoolDatabaseVerifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\CatalogTestCase;

class SchoolDatabaseVerificationTest extends CatalogTestCase
{
    public function test_connection_registration_encrypts_credentials_and_rejects_unauthorized_requests(): void
    {
        $school = School::factory()->create();
        $payload = ['database_name' => 'school_gestion', 'driver' => 'mysql', 'host' => 'localhost',
            'port' => 3306, 'username' => 'private_user', 'password' => 'private_password'];
        $url = "/api/v1/catalog/schools/{$school->uuid}/databases/gestion/connection";

        $this->putJson($url, $payload)->assertUnauthorized();
        $this->assertDatabaseCount('school_databases', 0);
        $this->actingAs($this->platformAdmin())->putJson($url, $payload)
            ->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertDontSee('private_user')->assertDontSee('private_password');
        $stored = DB::table('school_database_credentials')->value('connection_configuration');
        self::assertStringNotContainsString('private_password', $stored);
        self::assertStringNotContainsString('private_user', $stored);
    }

    public function test_connection_registration_rejects_invalid_configuration_without_replacing_existing_credentials(): void
    {
        $school = School::factory()->create();
        $url = "/api/v1/catalog/schools/{$school->uuid}/databases/lcd/connection";
        $payload = ['database_name' => 'school_lcd', 'driver' => 'mysql', 'host' => 'localhost',
            'port' => 3306, 'username' => 'old_user', 'password' => 'old_password'];
        $this->actingAs($this->platformAdmin())->putJson($url, $payload)->assertOk();
        $before = DB::table('school_database_credentials')->value('connection_configuration');
        $payload['host'] = '203.0.113.10';
        $payload['database_name'] = 'other_lcd';
        $this->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('host');
        self::assertSame($before, DB::table('school_database_credentials')->value('connection_configuration'));
        $this->assertDatabaseHas('school_databases', ['school_id' => $school->id, 'database_name' => 'school_lcd']);
    }

    /** @var array<string, string> */
    private array $temporaryDatabases = [];

    protected function tearDown(): void
    {
        foreach (array_keys($this->temporaryDatabases) as $connectionKey) {
            DB::purge($connectionKey);
        }

        foreach ($this->temporaryDatabases as $databasePath) {
            if (is_file($databasePath)) {
                unlink($databasePath);
            }
        }

        parent::tearDown();
    }

    public function test_superadministrator_can_verify_the_complete_gestion_database(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        $this->prepareSchoolDatabase($school, 'gestion', 'test_gestion');

        $this->actingAs($admin)
            ->postJson("/api/v1/catalog/schools/{$school->uuid}/databases/gestion/verify")
            ->assertOk()
            ->assertJsonPath('data.purpose', 'gestion')
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.schema_version', '2026.10.22.2');

        $this->assertDatabaseHas('school_databases', [
            'school_id' => $school->id,
            'purpose' => 'gestion',
            'status' => 'ready',
            'schema_version' => '2026.10.22.2',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'school_id' => $school->id,
            'actor_user_id' => $admin->id,
            'action' => 'school.database_verified',
        ]);

        $connectionName = app(SchoolDatabaseResolver::class)->connectionName($school, 'gestion');
        self::assertSame($this->temporaryDatabases['test_gestion'], DB::connection($connectionName)->getDatabaseName());
        app(SchoolDatabaseResolver::class)->disconnect($connectionName);
    }

    public function test_verification_does_not_ready_a_database_with_a_missing_required_table(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        $this->prepareSchoolDatabase($school, 'lcd', 'test_lcd');

        Schema::connection('test_lcd')->drop('lcd_signatures');

        $this->actingAs($admin)
            ->postJson("/api/v1/catalog/schools/{$school->uuid}/databases/lcd/verify")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'No se pudo verificar la BD escolar.')
            ->assertDontSee($this->temporaryDatabases['test_lcd']);

        $this->assertDatabaseHas('school_databases', [
            'school_id' => $school->id,
            'purpose' => 'lcd',
            'status' => 'pending',
        ]);
    }

    public function test_a_failed_reverification_clears_a_previously_ready_state(): void
    {
        $school = School::factory()->create();
        $this->prepareSchoolDatabase($school, 'lcd', 'test_reverify_lcd');
        $url = "/api/v1/catalog/schools/{$school->uuid}/databases/lcd/verify";
        $this->actingAs($this->platformAdmin())->postJson($url)->assertOk();
        Schema::connection('test_reverify_lcd')->drop('lcd_signatures');
        $this->postJson($url)->assertUnprocessable();
        $this->assertDatabaseHas('school_databases', [
            'school_id' => $school->id, 'purpose' => 'lcd', 'status' => 'pending',
            'schema_version' => null, 'last_verified_at' => null,
        ]);
    }

    public function test_credentials_are_encrypted_and_never_returned_by_the_api(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        config(['school-databases.allowed_drivers' => ['sqlite']]);

        $this->actingAs($admin)
            ->putJson("/api/v1/catalog/schools/{$school->uuid}/databases/gestion", [
                'database_name' => 'encrypted_school_database',
            ])
            ->assertOk();

        $response = $this->putJson("/api/v1/catalog/schools/{$school->uuid}/databases/gestion/credentials", [
            'driver' => 'sqlite',
            'host' => 'localhost',
            'port' => 3306,
            'username' => 'database_user',
            'password' => 'database-password-not-plain',
        ]);

        $response->assertOk()
            ->assertDontSee('database_user')
            ->assertDontSee('database-password-not-plain');

        $schoolDatabaseId = DB::table('school_databases')
            ->where('school_id', $school->id)
            ->where('purpose', 'gestion')
            ->value('id');
        $storedValue = DB::table('school_database_credentials')
            ->where('school_database_id', $schoolDatabaseId)
            ->value('connection_configuration');

        self::assertIsString($storedValue);
        self::assertStringNotContainsString('database_user', $storedValue);
        self::assertStringNotContainsString('database-password-not-plain', $storedValue);

        $this->getJson("/api/v1/catalog/schools/{$school->uuid}/configuration")
            ->assertOk()
            ->assertDontSee('database_user')
            ->assertDontSee('database-password-not-plain');

        $this->assertDatabaseHas('audit_events', [
            'school_id' => $school->id,
            'actor_user_id' => $admin->id,
            'action' => 'school.database_credentials_configured',
        ]);
    }

    public function test_credentials_reject_a_host_outside_the_server_connection_policy(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();

        $this->actingAs($admin)
            ->putJson("/api/v1/catalog/schools/{$school->uuid}/databases/gestion", [
                'database_name' => 'host_policy_school_database',
            ])
            ->assertOk();

        $this->putJson("/api/v1/catalog/schools/{$school->uuid}/databases/gestion/credentials", [
            'driver' => 'mariadb',
            'host' => '203.0.113.10',
            'port' => 3306,
            'username' => 'database_user',
            'password' => 'database-password-not-plain',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('host');

        $this->assertDatabaseCount('school_database_credentials', 0);
    }

    private function prepareSchoolDatabase(School $school, string $purpose, string $connectionKey): void
    {
        $databasePath = tempnam(sys_get_temp_dir(), "mateoapp_{$purpose}_");

        self::assertNotFalse($databasePath);
        $this->temporaryDatabases[$connectionKey] = $databasePath;

        config(['school-databases.allowed_drivers' => ['sqlite']]);
        config(["database.connections.{$connectionKey}" => [
            'driver' => 'sqlite',
            'database' => $databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge($connectionKey);

        foreach (SchoolDatabaseVerifier::expectedTablesFor($purpose) as $tableName) {
            Schema::connection($connectionKey)->create($tableName, function (Blueprint $table) use ($tableName): void {
                if (str_ends_with($tableName, '_schema_versions')) {
                    $table->string('version_code', 80)->primary();

                    return;
                }

                $table->id();
            });
        }

        DB::connection($connectionKey)->table("{$purpose}_schema_versions")->insert([
            'version_code' => '2026.10.22.2',
        ]);
        DB::purge($connectionKey);

        DB::table('school_databases')->insert([
            'school_id' => $school->id,
            'purpose' => $purpose,
            'connection_key' => $connectionKey,
            'database_name' => $databasePath,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $schoolDatabaseId = DB::table('school_databases')
            ->where('school_id', $school->id)
            ->where('purpose', $purpose)
            ->value('id');

        SchoolDatabaseCredential::query()->create([
            'school_database_id' => $schoolDatabaseId,
            'connection_configuration' => [
                'driver' => 'sqlite',
                'host' => 'localhost',
                'port' => 3306,
                'username' => 'test_user',
                'password' => 'test_password',
            ],
        ]);
    }
}
