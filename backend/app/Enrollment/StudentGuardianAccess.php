<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Restricciones explícitas por estudiante sin revocar la cuenta compartida. */
final class StudentGuardianAccess
{
    public static function excludeBlocked($query, ConnectionInterface $db, string $studentColumn, string $accountColumn): void
    {
        if ($db->getSchemaBuilder()->hasTable('gestion_student_guardian_access')) {
            $query->whereNotExists(fn ($blocked) => $blocked->selectRaw('1')->from('gestion_student_guardian_access as denied')
                ->whereColumn('denied.student_key', $studentColumn)->whereColumn('denied.platform_user_uuid', $accountColumn)->where('denied.status', 'blocked'));
        }
    }

    public function change(ConnectionInterface $db, int $schoolId, string $year, string $enrollmentKey, string $today, string $accountUuid, bool $allow, string $actor, ?string $ip): void
    {
        if (! $db->getSchemaBuilder()->hasTable('gestion_student_guardian_access')) {
            throw ValidationException::withMessages(['access' => 'La gestión de vínculos de matrícula aún no está disponible.']);
        }
        $db->transaction(function () use ($db, $schoolId, $year, $enrollmentKey, $today, $accountUuid, $allow, $actor, $ip): void {
            if (! $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['school' => 'La instalación del colegio no está disponible.']);
            }
            $service = new EnrollmentGuardianAccounts;
            $guardian = $service->primary($db, $year, $enrollmentKey, $today, true);
            $account = $service->verifiedAccount($db, $guardian->guardian_key, true);
            if (! $account || $account->platform_user_uuid !== $accountUuid) {
                throw ValidationException::withMessages(['account' => 'La cuenta verificada cambió o no existe; recarga la lista.']);
            }
            $member = DB::table('users as u')->join('school_memberships as m', 'm.user_id', '=', 'u.id')
                ->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')
                ->where('u.uuid', $accountUuid)->where('m.school_id', $schoolId)->where('r.role_key', 'guardian')
                ->when($allow, fn ($q) => $q->where('u.status', 'active')->where('m.status', 'active'))->exists();
            if (! $member) {
                throw ValidationException::withMessages(['account' => 'La cuenta no tiene una membresía activa de apoderado en este colegio.']);
            }
            $student = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->value('student_key');
            $now = now();
            $db->table('gestion_student_guardian_access')->updateOrInsert(
                ['student_key' => $student, 'platform_user_uuid' => $accountUuid],
                ['status' => $allow ? 'allowed' : 'blocked', 'changed_by_platform_user_uuid' => $actor, 'changed_at' => $now]
            );
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor,
                'actor_staff_key' => null, 'action' => $allow ? 'enrollment.guardian_access_restored' : 'enrollment.guardian_access_blocked',
                'target_type' => 'enrollment', 'target_key' => $enrollmentKey, 'metadata_json' => '{}', 'ip_address' => $ip, 'occurred_at' => $now]);
        });
    }
}
