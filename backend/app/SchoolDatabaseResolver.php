<?php

namespace App;

use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class SchoolDatabaseResolver
{
    /** @var list<string> */
    private const PURPOSES = ['gestion', 'lcd'];

    public function connectionName(School $school, string $purpose, bool $allowPending = false): string
    {
        $this->assertPurpose($purpose);

        $schoolDatabase = DB::table('school_databases')
            ->where('school_id', $school->id)
            ->where('purpose', $purpose)
            ->first(['id', 'database_name', 'status']);

        if ($schoolDatabase === null) {
            throw new RuntimeException('El colegio no tiene una BD configurada para este propósito.');
        }

        if (! $allowPending && $schoolDatabase->status !== 'ready') {
            throw new RuntimeException('La BD escolar todavía no está verificada.');
        }

        $credential = SchoolDatabaseCredential::query()
            ->where('school_database_id', $schoolDatabase->id)
            ->first();

        if ($credential === null) {
            throw new RuntimeException('La BD escolar no tiene credenciales configuradas.');
        }

        $connectionName = "school_{$school->id}_{$purpose}";
        DB::purge($connectionName);
        config(["database.connections.{$connectionName}" => $this->connectionSettings(
            $credential->connection_configuration,
            $schoolDatabase->database_name,
        )]);

        return $connectionName;
    }

    public function disconnect(string $connectionName): void
    {
        DB::purge($connectionName);
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    private function connectionSettings(array $configuration, string $databaseName): array
    {
        $driver = $configuration['driver'] ?? null;
        $host = $configuration['host'] ?? null;
        $port = $configuration['port'] ?? null;
        $username = $configuration['username'] ?? null;
        $password = $configuration['password'] ?? null;

        if (! is_string($driver) || ! in_array($driver, config('school-databases.allowed_drivers', []), true)) {
            throw new RuntimeException('El controlador de BD escolar no está permitido.');
        }

        if (! is_string($host) || ! in_array($host, config('school-databases.allowed_hosts', []), true) || ! is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('El servidor de BD escolar no está configurado correctamente.');
        }

        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            throw new RuntimeException('Las credenciales de BD escolar no están completas.');
        }

        return [
            'driver' => $driver,
            'host' => $host,
            'port' => $port,
            'database' => $databaseName,
            'username' => $username,
            'password' => $password,
            'charset' => config('school-databases.charset'),
            'collation' => config('school-databases.collation'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => [],
        ];
    }

    private function assertPurpose(string $purpose): void
    {
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new InvalidArgumentException('El propósito de BD es inválido.');
        }
    }
}
