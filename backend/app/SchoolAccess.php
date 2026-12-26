<?php

namespace App;

use App\Enrollment\GuardianSchoolEligibility;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

class SchoolAccess
{
    public static function canCustomizeBackground(User $user, School $school): bool
    {
        $roles = DB::table('school_memberships as m')->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')
            ->where('m.user_id', $user->id)->where('m.school_id', $school->id)->where('m.status', 'active')->pluck('r.role_key');

        return ! $roles->contains('guardian') || $roles->contains('school_admin') || $roles->contains('school_leadership') || $roles->contains('school_management') || $roles->contains('teacher') || $roles->contains('staff') || $roles->contains('asipro');
    }

    public static function assertMembership(User $user, School $school): void
    {
        $roles = DB::table('school_memberships as membership')
                ->join('school_membership_roles as roles', 'roles.membership_id', '=', 'membership.id')
                ->where('membership.school_id', $school->id)->where('membership.user_id', $user->id)
                ->where('membership.status', 'active')
                ->whereIn('roles.role_key', ['school_admin', 'school_leadership', 'school_management', 'teacher', 'staff', 'asipro', 'guardian', 'student'])
                ->pluck('roles.role_key');
        $otherRole = $roles->contains(fn ($role) => $role !== 'guardian');
        $allowed = $user->status === 'active' && $school->status === 'active'
            && ($otherRole || ($roles->contains('guardian') && self::guardianMayEnter($user, $school)));
        abort_unless($allowed, 403);
    }

    public static function guardianMayEnter(User $user, School $school): bool
    {
        $resolver = app(SchoolDatabaseResolver::class);
        $connection = null;
        try {
            $connection = $resolver->connectionName($school, 'gestion');
            $db = DB::connection($connection);
            $installation = $db->table('gestion_installations')->where('installation_id', 1)->first(['school_uuid', 'timezone']);
            if (! $installation || ! hash_equals($school->uuid, (string) $installation->school_uuid)
                || ! in_array($installation->timezone, timezone_identifiers_list(), true)) {
                abort(503, 'No fue posible verificar el acceso al colegio.');
            }

            return (new GuardianSchoolEligibility)->allows($db, $user->uuid, now($installation->timezone)->toDateString());
        } catch (Throwable $error) {
            report($error);
            abort(503, 'No fue posible verificar el acceso al colegio.');
        } finally {
            if ($connection !== null) {
                $resolver->disconnect($connection);
            }
        }
    }
}
