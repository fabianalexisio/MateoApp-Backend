<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CatalogSchemaVerificationTest extends TestCase
{
    public function test_it_requires_an_explicit_database_name(): void
    {
        $this->artisan('catalog:verify')
            ->expectsOutputToContain('Indique --expected-database')
            ->assertFailed();
    }

    public function test_it_rejects_a_different_database_before_reading_the_schema(): void
    {
        $this->artisan('catalog:verify', ['--expected-database' => 'otra_base'])
            ->expectsOutputToContain('no apunta a la BD esperada')
            ->assertFailed();
    }

    public function test_it_reports_missing_catalog_tables(): void
    {
        $this->artisan('catalog:verify', ['--expected-database' => ':memory:'])
            ->expectsOutputToContain('Falta la tabla users')
            ->assertFailed();
    }

    public function test_it_reports_missing_columns_in_an_existing_table(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->string('id');
        });

        $this->artisan('catalog:verify', ['--expected-database' => ':memory:'])
            ->expectsOutputToContain('Faltan columnas en users')
            ->assertFailed();
    }

    public function test_it_accepts_the_required_catalog_tables_and_columns(): void
    {
        $tables = [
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

        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns): void {
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }

        Schema::table('school_databases', function (Blueprint $table): void {
            $table->unique('database_name');
        });

        $this->artisan('catalog:verify', ['--expected-database' => ':memory:'])
            ->expectsOutputToContain('Estructura básica del Catálogo verificada')
            ->assertSuccessful();
    }
}
