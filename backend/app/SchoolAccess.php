<?php

namespace App;

use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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
        $allowed = $user->status === 'active' && $school->status === 'active'
            && DB::table('school_memberships as membership')
                ->join('school_membership_roles as roles', 'roles.membership_id', '=', 'membership.id')
                ->where('membership.school_id', $school->id)->where('membership.user_id', $user->id)
                ->where('membership.status', 'active')
                ->whereIn('roles.role_key', ['school_admin', 'school_leadership', 'school_management', 'teacher', 'staff', 'asipro', 'guardian', 'student'])
                ->exists();
        abort_unless($allowed, 403);
    }
}
