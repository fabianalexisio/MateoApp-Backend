<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CatalogSchema
{
    private const REQUIRED_COLUMNS = [
        'users' => ['id', 'uuid', 'name', 'email', 'password', 'status'],
        'platform_role_assignments' => ['user_id', 'role_key', 'granted_by_user_id'],
        'schools' => ['id', 'uuid', 'code', 'slug', 'name', 'status'],
        'school_memberships' => ['id', 'school_id', 'user_id', 'status'],
        'school_membership_roles' => ['membership_id', 'role_key'],
        'school_databases' => ['id', 'school_id', 'purpose', 'connection_key', 'database_name', 'status'],
        'school_database_credentials' => ['id', 'school_database_id', 'connection_configuration'],
        'platform_modules' => ['id', 'module_key', 'name', 'current_version', 'status', 'required_permissions', 'configuration_schema'],
        'platform_module_dependencies' => ['platform_module_id', 'required_module_id'],
        'school_modules' => ['school_id', 'module_key', 'platform_module_id', 'is_enabled', 'status', 'installed_version', 'configuration'],
        'module_installation_events' => ['id', 'school_id', 'platform_module_id', 'action', 'occurred_at'],
        'support_sessions' => ['id', 'actor_user_id', 'school_id', 'access_mode', 'expires_at'],
        'audit_events' => ['id', 'actor_user_id', 'school_id', 'action', 'occurred_at'],
    ];

    /** @return list<string> */
    public function problems(): array
    {
        $schema = Schema::connection(DB::getDefaultConnection());
        $problems = [];

        foreach (self::REQUIRED_COLUMNS as $table => $requiredColumns) {
            if (! $schema->hasTable($table)) {
                $problems[] = "Falta la tabla {$table}.";

                continue;
            }

            $missingColumns = array_diff($requiredColumns, $schema->getColumnListing($table));

            if ($missingColumns !== []) {
                $problems[] = "Faltan columnas en {$table}: ".implode(', ', $missingColumns).'.';
            }
        }

        if ($schema->hasTable('school_databases') && ! $schema->hasIndex('school_databases', ['database_name'], 'unique')) {
            $problems[] = 'Falta la restricción única de school_databases.database_name (SQL 002).';
        }

        return $problems;
    }
}
