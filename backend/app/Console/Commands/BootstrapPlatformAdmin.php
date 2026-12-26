<?php

namespace App\Console\Commands;

use App\CatalogAudit;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Throwable;

#[Signature('catalog:bootstrap-admin {--expected-database= : Nombre exacto de la BD Catálogo} {--name= : Nombre de la primera persona administradora} {--email= : Correo de la primera persona administradora}')]
#[Description('Crea una sola vez el primer superadministrador, solicitando la contraseña de forma oculta')]
class BootstrapPlatformAdmin extends Command
{
    public function handle(CatalogAudit $audit): int
    {
        $expectedDatabase = $this->option('expected-database');
        $name = $this->option('name');
        $email = $this->option('email');

        if (! is_string($expectedDatabase) || $expectedDatabase === '') {
            $this->error('Indique el nombre exacto de la BD Catálogo configurada.');

            return self::FAILURE;
        }

        try {
            $actualDatabase = DB::connection()->getDatabaseName();
        } catch (Throwable) {
            $this->error('No se pudo leer la configuración de la BD Catálogo.');

            return self::FAILURE;
        }

        if ($actualDatabase !== $expectedDatabase) {
            $this->error('La conexión configurada no apunta a la BD esperada.');

            return self::FAILURE;
        }

        try {
            $schemaReady = Schema::hasTable('users')
                && Schema::hasTable('platform_role_assignments')
                && Schema::hasTable('audit_events')
                && Schema::hasTable('school_databases')
                && Schema::hasIndex('school_databases', ['database_name'], 'unique');
            $hasUsers = $schemaReady && User::query()->exists();
        } catch (Throwable) {
            $this->error('No se pudo consultar el Catálogo. Revise la conexión sin compartir credenciales.');

            return self::FAILURE;
        }

        if (! $schemaReady) {
            $this->error('El esquema del Catálogo está incompleto.');

            return self::FAILURE;
        }

        if ($hasUsers) {
            $this->error('El Catálogo ya contiene usuarios. Este comando no puede repetirse.');

            return self::FAILURE;
        }

        $password = $this->secret('Contraseña (mínimo 14 caracteres, mayúscula, minúscula, número y símbolo)');
        $confirmation = $this->secret('Repita la contraseña');
        $email = is_string($email) ? Str::lower($email) : '';

        $validator = Validator::make(
            compact('name', 'email', 'password', 'confirmation'),
            [
                'name' => ['required', 'string', 'max:150'],
                'email' => ['required', 'email', 'max:191'],
                'password' => ['required', Password::min(14)->mixedCase()->numbers()->symbols()],
                'confirmation' => ['same:password'],
            ],
        );

        if ($validator->fails()) {
            $this->error('Nombre, correo o contraseña inválidos; no se creó la cuenta.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($audit, $name, $email, $password): void {
                if (User::query()->lockForUpdate()->exists()) {
                    throw new \RuntimeException('El Catálogo ya contiene usuarios.');
                }

                $user = User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                ]);
                $user->status = 'active';
                $user->save();

                DB::table('platform_role_assignments')->insert([
                    'user_id' => $user->id,
                    'role_key' => 'superadmin',
                    'granted_at' => now(),
                ]);

                $audit->record('platform.bootstrap_admin', $user->id, targetType: 'user', targetId: $user->uuid);
            });
        } catch (Throwable) {
            $this->error('No se pudo crear la cuenta. Revise la BD y confirme que siga vacía.');

            return self::FAILURE;
        }

        $this->info('Superadministrador creado. La contraseña no se muestra ni se guarda en texto plano.');

        return self::SUCCESS;
    }
}
