<?php

namespace Tests\Feature;

use App\Models\School;
use Illuminate\Support\Facades\DB;
use Tests\CatalogTestCase;

class ConfigureSchoolDatabaseCommandTest extends CatalogTestCase
{
    public function test_it_configures_and_encrypts_a_school_database_without_command_line_secrets(): void
    {
        $administrator = $this->platformAdmin();
        $school = School::factory()->create(['name' => 'Colegio de prueba']);

        $this->artisan("catalog:configure-school-database {$school->uuid} gestion --actor={$administrator->email}")
            ->expectsQuestion('Nombre completo de la BD escolar', 'colegio_gestion')
            ->expectsQuestion('Controlador de BD', 'mariadb')
            ->expectsQuestion('Servidor de BD', '127.0.0.1')
            ->expectsQuestion('Puerto de BD', '3306')
            ->expectsQuestion('Usuario de la BD escolar', 'gestion_user')
            ->expectsQuestion('Contraseña de la BD escolar (no se mostrará)', 'una-clave-de-prueba')
            ->expectsConfirmation('Se configurará la BD gestion del colegio Colegio de prueba y se invalidará su verificación anterior. ¿Continuar?', 'yes')
            ->expectsOutput('Conexión cifrada y guardada. La BD quedó pendiente hasta verificar su esquema.')
            ->assertSuccessful();

        $schoolDatabase = DB::table('school_databases')
            ->where('school_id', $school->id)
            ->where('purpose', 'gestion')
            ->first();

        self::assertNotNull($schoolDatabase);
        self::assertSame('colegio_gestion', $schoolDatabase->database_name);
        self::assertSame('pending', $schoolDatabase->status);

        $storedCredentials = (string) DB::table('school_database_credentials')
            ->where('school_database_id', $schoolDatabase->id)
            ->value('connection_configuration');

        self::assertStringNotContainsString('una-clave-de-prueba', $storedCredentials);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $administrator->id,
            'school_id' => $school->id,
            'action' => 'school.database_credentials_configured',
        ]);
    }
}
