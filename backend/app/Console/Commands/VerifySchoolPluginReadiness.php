<?php

namespace App\Console\Commands;

use App\Models\School;
use App\SchoolDatabaseResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('school:verify-plugins {--expected-database= : Nombre exacto de la BD Catálogo} {--positions : Comprueba también la estructura de cargos}')]
#[Description('Verifica sin leer ni modificar registros personales el esquema requerido por Directorio y Usuarios')]
class VerifySchoolPluginReadiness extends Command
{
    public function handle(SchoolDatabaseResolver $resolver): int
    {
        $expected = $this->option('expected-database');
        try {
            $actual = DB::connection()->getDatabaseName();
        } catch (Throwable) {
            $this->error('No fue posible verificar la conexión al Catálogo.');

            return self::FAILURE;
        }
        if (! is_string($expected) || $expected === '' || $actual !== $expected) {
            $this->error('La conexión no apunta al Catálogo esperado. No se consultaron colegios.');

            return self::FAILURE;
        }
        $failed = false;
        $checked = 0;
        $schools = School::query()->whereIn('status', ['active', 'draft'])->orderBy('code')->get();
        foreach ($schools as $school) {
            $configuration = DB::table('school_databases')->where('school_id', $school->id)->where('purpose', 'gestion')->first(['database_name', 'status']);
            if ($configuration === null || $configuration->status !== 'ready') {
                $this->warn($school->code.' | Gestión no está lista; no se verificó.');
                $failed = $failed || $school->status === 'active';

                continue;
            }
            $name = null;
            try {
                $name = $resolver->connectionName($school, 'gestion');
                $connection = DB::connection($name);
                if (! hash_equals($configuration->database_name, (string) $connection->getDatabaseName())) {
                    throw new \RuntimeException('Conexión no coincide.');
                }
                $schema = $connection->getSchemaBuilder();
                $tables = [
                    'gestion_people' => ['person_key', 'document_type', 'document_number', 'given_names', 'paternal_surname', 'maternal_surname', 'birth_date', 'email', 'phone', 'created_at', 'updated_at'],
                    'gestion_staff' => ['staff_key', 'person_key', 'platform_user_uuid', 'employment_status', 'created_at', 'updated_at'],
                    'gestion_audit_events' => ['audit_event_key', 'actor_platform_user_uuid', 'actor_staff_key', 'action', 'target_type', 'target_key', 'metadata_json', 'ip_address', 'occurred_at'],
                ];
                if ($this->option('positions')) {
                    $tables['gestion_staff_positions'] = ['position_key', 'staff_key', 'title', 'created_at', 'updated_at'];
                }
                foreach ($tables as $table => $columns) {
                    if (! $schema->hasTable($table) || ! $schema->hasColumns($table, $columns)) {
                        throw new \RuntimeException('Faltan tablas o columnas.');
                    }
                }
                if (! $schema->hasIndex('gestion_people', ['document_type', 'document_number'], 'unique')
                    || ! $schema->hasIndex('gestion_staff', ['person_key'], 'unique')
                    || ! $schema->hasIndex('gestion_staff', ['platform_user_uuid'], 'unique')) {
                    throw new \RuntimeException('Faltan índices únicos.');
                }
                if ($this->option('positions') && ! $schema->hasIndex('gestion_staff_positions', ['staff_key', 'title'], 'unique')) {
                    throw new \RuntimeException('Falta el índice único de cargos.');
                }
                if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $engines = $connection->select("SELECT ENGINE as engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ('gestion_people', 'gestion_staff', 'gestion_audit_events')", [$configuration->database_name]);
                    if (count($engines) !== 3 || collect($engines)->contains(fn (object $row): bool => strcasecmp((string) $row->engine, 'InnoDB') !== 0)) {
                        throw new \RuntimeException('El motor no soporta las transacciones requeridas.');
                    }
                    if ($this->option('positions')) {
                        $positionsEngine = $connection->selectOne('SELECT ENGINE as engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$configuration->database_name, 'gestion_staff_positions']);
                        $foreignKey = $connection->selectOne('SELECT COUNT(*) as total FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?', [$configuration->database_name, 'gestion_staff_positions', 'staff_key', 'gestion_staff', 'staff_key']);
                        if ($positionsEngine === null || strcasecmp((string) $positionsEngine->engine, 'InnoDB') !== 0 || (int) $foreignKey->total !== 1) {
                            throw new \RuntimeException('La tabla de cargos no tiene motor o relación esperados.');
                        }
                    }
                }
                $checked++;
                $this->info($school->code.' | esquema e índices OK');
            } catch (Throwable) {
                $failed = true;
                $this->error($school->code.' | no fue posible verificar el esquema requerido.');
            } finally {
                if ($name !== null) {
                    $resolver->disconnect($name);
                }
            }
        }
        if ($checked === 0) {
            $this->error('No se verificaron bases Gestión listas.');

            return self::FAILURE;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
