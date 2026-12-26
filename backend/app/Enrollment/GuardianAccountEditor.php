<?php

namespace App\Enrollment;

use App\CatalogAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Modifica solo cuentas locales exclusivas del colegio y sin otros privilegios. */
final class GuardianAccountEditor
{
    public function update(int $schoolId, string $uuid, int $actorId, array $data, ?string $ip): void
    {
        DB::transaction(function () use ($schoolId, $uuid, $actorId, $data, $ip): void {
            $user = DB::table('users')->where('uuid', $uuid)->lockForUpdate()->first();
            if (! $user || $user->status !== 'active' || (int) $user->id === $actorId) {
                throw ValidationException::withMessages(['account' => 'La cuenta no está disponible para edición.']);
            }
            $memberships = DB::table('school_memberships')->where('user_id', $user->id)->lockForUpdate()->get();
            if ($memberships->count() !== 1 || (int) $memberships[0]->school_id !== $schoolId || $memberships[0]->status !== 'active') {
                throw ValidationException::withMessages(['account' => 'La cuenta compartida o inactiva debe administrarse mediante otro procedimiento.']);
            }
            $roles = DB::table('school_membership_roles')->where('membership_id', $memberships[0]->id)->pluck('role_key')->all();
            if ($roles !== ['guardian'] || DB::table('platform_role_assignments')->where('user_id', $user->id)->exists()) {
                throw ValidationException::withMessages(['account' => 'La cuenta tiene otros permisos y no puede editarse desde apoderados.']);
            }
            if ($user->email_verified_at !== null || DB::table('user_auth_identities')->where('user_id', $user->id)->whereNull('revoked_at')->exists()) {
                throw ValidationException::withMessages(['account' => 'La cuenta tiene un acceso personal vinculado y requiere otro procedimiento de administración.']);
            }
            $updates = ['updated_at' => now()];
            if (array_key_exists('username', $data)) {
                $username = Str::lower(trim($data['username']));
                if (DB::table('users')->whereRaw('LOWER(username) = ?', [$username])->where('id', '!=', $user->id)->exists()) {
                    throw ValidationException::withMessages(['username' => 'Este nombre de usuario ya está en uso.']);
                }
                $updates['username'] = $username;
            }
            if (array_key_exists('password', $data)) {
                $driver = config('session.driver');
                $databaseSessions = $driver === 'database' && config('session.connection') === null;
                $newGuardianAccount = $driver === 'file' && DB::table('audit_events')->where('school_id', $schoolId)
                    ->where('action', 'guardian.account_provisioning_completed')->where('target_id', $uuid)->exists();
                if (! $databaseSessions && ! $newGuardianAccount) {
                    throw ValidationException::withMessages(['password' => 'No se pueden invalidar con seguridad las sesiones de esta cuenta.']);
                }
                $updates['password'] = Hash::make($data['password']);
                $updates['remember_token'] = Str::random(60);
                if ($databaseSessions) {
                    DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
                }
            }
            DB::table('users')->where('id', $user->id)->update($updates);
            app(CatalogAudit::class)->record('guardian.account_updated', $actorId, $schoolId, 'user', $uuid,
                ['username_changed' => array_key_exists('username', $data), 'password_changed' => array_key_exists('password', $data)], ipAddress: $ip);
        });
    }
}
