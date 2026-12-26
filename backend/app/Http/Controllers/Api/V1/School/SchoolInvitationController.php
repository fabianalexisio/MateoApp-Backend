<?php

namespace App\Http\Controllers\Api\V1\School;

use App\CatalogAudit;
use App\Http\Controllers\Controller;
use App\Mail\SchoolInvitationMail;
use App\Models\School;
use App\Models\User;
use App\SchoolDatabaseResolver;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Ramsey\Uuid\Uuid;
use Throwable;

class SchoolInvitationController extends Controller
{
    public function store(Request $request, School $school, SchoolUsersController $access, CatalogAudit $audit, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $access->authorizePlugin($request, $school);
        $request->merge(['email' => Str::lower(trim((string) $request->input('email', '')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:191'],
            'roles' => ['required', 'array', 'min:1', 'max:5'],
            'roles.*' => ['required', 'distinct', Rule::in(['school_leadership', 'school_management', 'teacher', 'staff', 'asipro'])],
            'staff_key' => ['sometimes', 'nullable', 'ulid'],
        ]);
        if (! empty($data['staff_key'])) {
            try {
                $reserved = $this->staffUserUuid($school, $data['staff_key']);
                $record = $this->inSchool($school, $resolver, fn (ConnectionInterface $db) => $db->table('gestion_staff')->where('staff_key', $data['staff_key'])->first(['platform_user_uuid']));
                $available = $record !== null && ($record->platform_user_uuid === null
                    || ($record->platform_user_uuid === $reserved && ! User::query()->where('uuid', $reserved)->exists()));
                if (! $available) {
                    return response()->json(['message' => 'El funcionario no está disponible para vincular.'], 422);
                }
            } catch (Throwable) {
                return response()->json(['message' => 'No fue posible consultar el directorio.'], 503);
            }
        }
        $frontend = parse_url((string) config('app.frontend_url'));
        if (! config('mail.transactional_enabled') || config('mail.default') !== 'smtp' || ! is_array($frontend) || ($frontend['scheme'] ?? '') !== 'https' || empty($frontend['host']) || isset($frontend['user']) || isset($frontend['pass'])) {
            return response()->json(['message' => 'La invitación por correo no está configurada.'], 503);
        }
        if (User::query()->where('email', $data['email'])->exists()) {
            return response()->json(['code' => 'existing_account', 'message' => 'Esta cuenta ya existe; solicita su incorporación desde la consola central.'], 409);
        }
        $token = bin2hex(random_bytes(32));
        $uuid = (string) Str::uuid();
        DB::transaction(function () use ($school, $request, $data, $token, $uuid, $audit): void {
            DB::table('schools')->where('id', $school->id)->lockForUpdate()->first();
            DB::table('school_invitations')->where('school_id', $school->id)->where('email', $data['email'])->whereIn('status', ['pending', 'sending'])->update(['status' => 'cancelled', 'updated_at' => now()]);
            if (! empty($data['staff_key'])) {
                DB::table('school_invitations')->where('school_id', $school->id)->where('staff_key', $data['staff_key'])->whereIn('status', ['pending', 'sending'])->update(['status' => 'cancelled', 'updated_at' => now()]);
            }
            DB::table('school_invitations')->insert([
                'uuid' => $uuid, 'school_id' => $school->id, 'invited_by_user_id' => $request->user()->id,
                'name' => trim($data['name']), 'email' => $data['email'], 'roles' => json_encode($data['roles'], JSON_THROW_ON_ERROR), 'staff_key' => $data['staff_key'] ?? null,
                'token_hash' => hash('sha256', $token), 'status' => 'sending', 'expires_at' => now()->addHours(48), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record('school.invitation_created', $request->user()->id, $school->id, 'school_invitation', $uuid, ['roles' => $data['roles']], ipAddress: $request->ip());
        });
        $base = 'https://'.$frontend['host'].(isset($frontend['port']) ? ':'.$frontend['port'] : '');
        $link = $base.'/escolar/#invitation='.$token;
        try {
            Mail::to($data['email'])->send(new SchoolInvitationMail($school->name, $link));
        } catch (Throwable) {
            DB::table('school_invitations')->where('uuid', $uuid)->where('status', 'sending')->update(['status' => 'failed', 'updated_at' => now()]);

            return response()->json(['message' => 'No fue posible enviar la invitación.'], 503);
        }
        $sent = DB::table('school_invitations')->where('uuid', $uuid)->where('status', 'sending')->update(['status' => 'pending', 'updated_at' => now()]);
        if ($sent !== 1) {
            return response()->json(['message' => 'La invitación fue reemplazada por una solicitud posterior.'], 422);
        }

        return response()->json(['message' => 'Invitación enviada.'], 201)->header('Cache-Control', 'private, no-store');
    }

    public function accept(Request $request, CatalogAudit $audit, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'password' => ['required', 'confirmed', Password::min(14)->mixedCase()->numbers()->symbols()],
        ]);
        try {
            $result = DB::transaction(function () use ($data, $request, $audit, $resolver): string {
                $invite = DB::table('school_invitations')->where('token_hash', hash('sha256', $data['token']))->lockForUpdate()->first();
                if (! $invite || $invite->status !== 'pending' || now()->greaterThanOrEqualTo($invite->expires_at)) {
                    return 'invalid';
                }
                $school = School::query()->whereKey($invite->school_id)->where('status', 'active')->first();
                $issuer = DB::table('school_memberships as m')->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')
                    ->join('users as u', 'u.id', '=', 'm.user_id')->where('m.school_id', $invite->school_id)
                    ->where('m.user_id', $invite->invited_by_user_id)->where('m.status', 'active')->where('r.role_key', 'school_admin')->where('u.status', 'active')->exists();
                $enabled = DB::table('school_modules as installation')->join('platform_modules as module', 'module.id', '=', 'installation.platform_module_id')
                    ->where('installation.school_id', $invite->school_id)->whereColumn('installation.module_key', 'module.module_key')
                    ->whereIn('module.module_key', ['directory', 'school-users'])->whereIn('module.status', ['available', 'experimental'])
                    ->where('installation.status', 'enabled')->where('installation.is_enabled', true)->distinct()->count('module.module_key') === 2;
                if (! $school || ! $issuer || ! $enabled || User::query()->where('email', $invite->email)->exists()) {
                    return 'invalid';
                }
                $roles = json_decode($invite->roles, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($roles) || count($roles) < 1 || array_diff($roles, ['school_leadership', 'school_management', 'teacher', 'staff', 'asipro'])) {
                    return 'invalid';
                }
                $user = new User(['name' => $invite->name, 'email' => $invite->email, 'password' => $data['password']]);
                $user->uuid = $invite->staff_key === null ? $invite->uuid : $this->staffUserUuid($school, $invite->staff_key);
                $user->email_verified_at = now();
                $user->status = 'active';
                $user->save();
                $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $user->id, 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                foreach (array_unique($roles) as $role) {
                    DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => $role, 'granted_by_user_id' => $invite->invited_by_user_id, 'granted_at' => now()]);
                }
                if ($invite->staff_key !== null) {
                    $linked = $this->inSchool($school, $resolver, fn (ConnectionInterface $db) => $db->transaction(function () use ($db, $invite, $user): bool {
                        $staff = $db->table('gestion_staff')->where('staff_key', $invite->staff_key)->lockForUpdate()->first(['platform_user_uuid']);
                        if ($staff === null || ($staff->platform_user_uuid !== null && $staff->platform_user_uuid !== $user->uuid)) {
                            return false;
                        }
                        if ($staff->platform_user_uuid === null) {
                            $db->table('gestion_staff')->where('staff_key', $invite->staff_key)->update(['platform_user_uuid' => $user->uuid, 'updated_at' => now()]);
                            $db->table('gestion_audit_events')->insert([
                                'audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $user->uuid,
                                'actor_staff_key' => null, 'action' => 'school_users.invitation_linked',
                                'target_type' => 'staff', 'target_key' => $invite->staff_key,
                                'metadata_json' => null, 'ip_address' => null, 'occurred_at' => now(),
                            ]);
                        }

                        return true;
                    }));
                    if (! $linked) {
                        throw new \RuntimeException('El vínculo del funcionario no está disponible.');
                    }
                }
                DB::table('school_invitations')->where('id', $invite->id)->update(['status' => 'accepted', 'accepted_at' => now(), 'updated_at' => now()]);
                $audit->record('school.invitation_accepted', $user->id, $school->id, 'school_invitation', $invite->uuid, ['roles' => $roles], ipAddress: $request->ip());

                return 'accepted';
            });
        } catch (Throwable) {
            return response()->json(['message' => 'No fue posible activar la invitación.'], 503);
        }
        if ($result !== 'accepted') {
            return response()->json(['code' => 'invalid_invitation', 'message' => 'La invitación no está disponible.'], 422);
        }

        return response()->json(['message' => 'Cuenta creada. Ya puedes ingresar.'])->header('Cache-Control', 'private, no-store');
    }

    private function inSchool(School $school, SchoolDatabaseResolver $resolver, callable $operation): mixed
    {
        $name = null;
        try {
            $name = $resolver->connectionName($school, 'gestion');

            return $operation(DB::connection($name));
        } finally {
            if ($name !== null) {
                $resolver->disconnect($name);
            }
        }
    }

    private function staffUserUuid(School $school, string $staffKey): string
    {
        return Uuid::uuid5($school->uuid, 'mateoapp-staff:'.$staffKey)->toString();
    }
}
