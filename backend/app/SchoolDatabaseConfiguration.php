<?php

namespace App;

use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class SchoolDatabaseConfiguration
{
    /** @var list<string> */
    private const PURPOSES = ['gestion', 'lcd'];

    public function configure(
        School $school,
        string $purpose,
        string $databaseName,
        User $actor,
        ?string $ipAddress = null,
    ): void {
        $this->assertPurpose($purpose);

        if ($databaseName === DB::connection()->getDatabaseName()) {
            throw new InvalidArgumentException('La BD escolar no puede ser el Catálogo.');
        }

        $databaseExists = DB::table('school_databases')
            ->where('database_name', $databaseName)
            ->where(function ($query) use ($school, $purpose): void {
                $query->where('school_id', '!=', $school->id)->orWhere('purpose', '!=', $purpose);
            })
            ->exists();

        if ($databaseExists) {
            throw new InvalidArgumentException('Esta BD escolar ya está asignada.');
        }

        DB::transaction(function () use ($school, $purpose, $databaseName, $actor, $ipAddress): void {
            $existing = DB::table('school_databases')
                ->where('school_id', $school->id)
                ->where('purpose', $purpose)
                ->first();

            if ($existing === null) {
                DB::table('school_databases')->insert([
                    'school_id' => $school->id,
                    'purpose' => $purpose,
                    'connection_key' => "school_{$school->id}_{$purpose}",
                    'database_name' => $databaseName,
                    'status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('school_databases')
                    ->where('id', $existing->id)
                    ->update([
                        'database_name' => $databaseName,
                        'status' => 'pending',
                        'schema_version' => null,
                        'last_verified_at' => null,
                        'updated_at' => now(),
                    ]);

                SchoolDatabaseCredential::query()
                    ->where('school_database_id', $existing->id)
                    ->delete();
            }

            app(CatalogAudit::class)->record(
                'school.database_configured',
                $actor->id,
                $school->id,
                'school_database',
                $purpose,
                ['purpose' => $purpose],
                ipAddress: $ipAddress,
            );
        });
    }

    /** @param array{driver: string, host: string, port: int, username: string, password: string} $credentials */
    public function storeCredentials(
        School $school,
        string $purpose,
        array $credentials,
        User $actor,
        ?string $ipAddress = null,
    ): void {
        $this->assertPurpose($purpose);

        $schoolDatabase = DB::table('school_databases')
            ->where('school_id', $school->id)
            ->where('purpose', $purpose)
            ->first(['id']);

        if ($schoolDatabase === null) {
            throw new RuntimeException('Configure primero la BD escolar.');
        }

        DB::transaction(function () use ($schoolDatabase, $credentials, $school, $purpose, $actor, $ipAddress): void {
            SchoolDatabaseCredential::query()->updateOrCreate(
                ['school_database_id' => $schoolDatabase->id],
                ['connection_configuration' => $credentials],
            );

            DB::table('school_databases')
                ->where('id', $schoolDatabase->id)
                ->update([
                    'status' => 'pending',
                    'schema_version' => null,
                    'last_verified_at' => null,
                    'updated_at' => now(),
                ]);

            app(CatalogAudit::class)->record(
                'school.database_credentials_configured',
                $actor->id,
                $school->id,
                'school_database',
                $purpose,
                ['purpose' => $purpose],
                ipAddress: $ipAddress,
            );
        });
    }

    public function markVerified(
        School $school,
        string $purpose,
        string $schemaVersion,
        User $actor,
        ?string $ipAddress = null,
    ): void {
        $this->assertPurpose($purpose);

        $updated = DB::table('school_databases')
            ->where('school_id', $school->id)
            ->where('purpose', $purpose)
            ->update([
                'status' => 'ready',
                'schema_version' => $schemaVersion,
                'last_verified_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new RuntimeException('La BD escolar no está configurada.');
        }

        app(CatalogAudit::class)->record(
            'school.database_verified',
            $actor->id,
            $school->id,
            'school_database',
            $purpose,
            ['purpose' => $purpose, 'schema_version' => $schemaVersion],
            ipAddress: $ipAddress,
        );
    }

    public function assertPurpose(string $purpose): void
    {
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new InvalidArgumentException('Propósito de BD desconocido.');
        }
    }
}
