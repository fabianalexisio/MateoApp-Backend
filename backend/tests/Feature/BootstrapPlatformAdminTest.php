<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\CatalogTestCase;

class BootstrapPlatformAdminTest extends CatalogTestCase
{
    public function test_it_refuses_an_unexpected_database(): void
    {
        $this->artisan('catalog:bootstrap-admin', [
            '--expected-database' => 'otra_base',
            '--name' => 'Administrador',
            '--email' => 'admin@example.test',
        ])->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_refuses_bootstrap_before_the_isolation_constraint_exists(): void
    {
        Schema::table('school_databases', function (Blueprint $table): void {
            $table->dropUnique('school_databases_database_name_unique');
        });

        $this->artisan('catalog:bootstrap-admin', [
            '--expected-database' => ':memory:',
            '--name' => 'Administrador',
            '--email' => 'admin@example.test',
        ])->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_creates_a_single_admin_with_a_hashed_password(): void
    {
        $options = [
            '--expected-database' => ':memory:',
            '--name' => 'Administrador',
            '--email' => 'admin@example.test',
        ];

        $this->artisan('catalog:bootstrap-admin', $options)
            ->expectsQuestion('Contraseña (mínimo 14 caracteres, mayúscula, minúscula, número y símbolo)', 'UnaClaveSegura2027!')
            ->expectsQuestion('Repita la contraseña', 'UnaClaveSegura2027!')
            ->assertSuccessful();

        $user = DB::table('users')->first();
        self::assertTrue(Hash::check('UnaClaveSegura2027!', $user->password));
        $this->assertDatabaseHas('platform_role_assignments', ['user_id' => $user->id, 'role_key' => 'superadmin']);
        $this->assertDatabaseHas('audit_events', ['actor_user_id' => $user->id, 'action' => 'platform.bootstrap_admin']);

        $this->artisan('catalog:bootstrap-admin', $options)->assertFailed();
        $this->assertDatabaseCount('users', 1);
    }
}
