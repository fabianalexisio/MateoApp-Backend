<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Models\User;
use App\SchoolDatabaseConfiguration;
use App\SchoolDatabaseVerifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

#[Signature('catalog:configure-school-database
    {school : UUID del colegio ya creado en el Catálogo}
    {purpose : gestion o lcd}
    {--actor= : Correo del superadministrador que ejecuta la acción}
    {--verify : Verifica la estructura tras guardar las credenciales}')]
#[Description('Registra y cifra de forma interactiva la conexión de Gestión o LCD de un colegio')]
class ConfigureSchoolDatabase extends Command
{
    public function handle(SchoolDatabaseConfiguration $configuration, SchoolDatabaseVerifier $verifier): int
    {
        $school = School::query()->where('uuid', $this->argument('school'))->first();

        if ($school === null) {
            $this->error('No existe el colegio indicado en el Catálogo.');

            return self::FAILURE;
        }

        $purpose = (string) $this->argument('purpose');

        try {
            $configuration->assertPurpose($purpose);
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $actor = $this->actor();

        if ($actor === null) {
            return self::FAILURE;
        }

        $databaseName = $this->ask('Nombre completo de la BD escolar');
        $driver = $this->choice('Controlador de BD', config('school-databases.allowed_drivers', []));
        $host = $this->choice('Servidor de BD', config('school-databases.allowed_hosts', []));
        $port = $this->ask('Puerto de BD', 3306);
        $username = $this->ask('Usuario de la BD escolar');
        $password = $this->secret('Contraseña de la BD escolar (no se mostrará)');

        $credentials = [
            'driver' => $driver,
            'host' => $host,
            'port' => filter_var($port, FILTER_VALIDATE_INT),
            'username' => $username,
            'password' => $password,
        ];

        $validator = Validator::make(
            ['database_name' => $databaseName, ...$credentials],
            [
                'database_name' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
                'driver' => ['required', 'string', Rule::in(config('school-databases.allowed_drivers', []))],
                'host' => ['required', 'string', Rule::in(config('school-databases.allowed_hosts', []))],
                'port' => ['required', 'integer', 'between:1,65535'],
                'username' => ['required', 'string', 'max:191'],
                'password' => ['required', 'string', 'max:255'],
            ],
        );

        if ($validator->fails()) {
            $this->error('Los datos de conexión no son válidos. No se guardó nada.');

            return self::FAILURE;
        }

        if (! $this->confirm("Se configurará la BD {$purpose} del colegio {$school->name} y se invalidará su verificación anterior. ¿Continuar?")) {
            $this->warn('Operación cancelada. No se guardó nada.');

            return self::FAILURE;
        }

        try {
            $configuration->configure($school, $purpose, $databaseName, $actor);
            $configuration->storeCredentials($school, $purpose, $credentials, $actor);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('No se pudo guardar la configuración. Revise el Catálogo sin compartir credenciales.');

            return self::FAILURE;
        }

        if ($this->option('verify')) {
            try {
                $schemaVersion = $verifier->verify($school, $purpose);
                $configuration->markVerified($school, $purpose, $schemaVersion, $actor);
            } catch (Throwable) {
                $this->error('Las credenciales se guardaron, pero no se pudo verificar el esquema. La BD permanece pendiente.');

                return self::FAILURE;
            }

            $this->info("Conexión cifrada, verificada y lista con esquema {$schemaVersion}.");

            return self::SUCCESS;
        }

        $this->info('Conexión cifrada y guardada. La BD quedó pendiente hasta verificar su esquema.');

        return self::SUCCESS;
    }

    private function actor(): ?User
    {
        $email = $this->option('actor');
        $email = is_string($email) && $email !== '' ? $email : $this->ask('Correo del superadministrador responsable');
        $actor = is_string($email) ? User::query()->where('email', $email)->first() : null;

        if ($actor === null || $actor->status !== 'active' || ! $actor->hasPlatformRole('superadmin')) {
            $this->error('Se requiere un superadministrador activo del Catálogo.');

            return null;
        }

        return $actor;
    }
}
