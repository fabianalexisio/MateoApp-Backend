<?php

namespace App\Http\Controllers\Api\V1\School;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\SchoolAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class MySchoolController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $schools = DB::table('schools as school')
            ->join('school_memberships as membership', 'membership.school_id', '=', 'school.id')
            ->where('membership.user_id', $request->user()->id)
            ->where('membership.status', 'active')
            ->where('school.status', 'active')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('school_membership_roles as role')
                    ->whereColumn('role.membership_id', 'membership.id')
                    ->whereIn('role.role_key', ['school_admin', 'school_leadership', 'school_management', 'teacher', 'staff', 'asipro', 'guardian', 'student']);
            })
            ->orderBy('school.name')->orderBy('school.uuid')
            ->get(['school.id', 'school.uuid', 'school.code', 'school.name', 'membership.id as membership_id']);

        $administratorMemberships = DB::table('school_membership_roles')
            ->whereIn('membership_id', $schools->pluck('membership_id'))
            ->where('role_key', 'school_admin')->pluck('membership_id')->all();
        $leadershipMemberships = DB::table('school_membership_roles')
            ->whereIn('membership_id', $schools->pluck('membership_id'))
            ->where('role_key', 'school_leadership')->pluck('membership_id')->all();
        $guardianMemberships = DB::table('school_membership_roles')
            ->whereIn('membership_id', $schools->pluck('membership_id'))
            ->where('role_key', 'guardian')->pluck('membership_id')->all();
        $otherMemberships = DB::table('school_membership_roles')
            ->whereIn('membership_id', $schools->pluck('membership_id'))
            ->whereIn('role_key', ['school_admin', 'school_leadership', 'school_management', 'teacher', 'staff', 'asipro', 'student'])
            ->pluck('membership_id')->all();
        $eligibleGuardians = [];
        foreach ($schools as $school) {
            if (! in_array($school->membership_id, $guardianMemberships, true)) {
                continue;
            }
            try {
                if (SchoolAccess::guardianMayEnter($request->user(), School::findOrFail($school->id))) {
                    $eligibleGuardians[] = $school->membership_id;
                }
            } catch (Throwable $error) {
                if (! in_array($school->membership_id, $otherMemberships, true)) {
                    throw $error;
                }
            }
        }
        $guardianMemberships = $eligibleGuardians;
        $schools = $schools->filter(fn (object $school): bool =>
            in_array($school->membership_id, $guardianMemberships, true)
            || in_array($school->membership_id, $otherMemberships, true)
        )->values();

        $modules = DB::table('school_modules as installation')
            ->join('platform_modules as module', 'module.id', '=', 'installation.platform_module_id')
            ->whereIn('installation.school_id', $schools->pluck('id'))
            ->whereColumn('installation.module_key', 'module.module_key')
            ->whereIn('module.status', ['available', 'experimental'])
            ->where('installation.status', 'enabled')
            ->where('installation.is_enabled', true)
            ->orderBy('module.name')
            ->get(['installation.school_id', 'module.module_key', 'module.name'])
            ->groupBy('school_id');

        $result = $schools->map(fn (object $school): array => [
            'uuid' => $school->uuid,
            'code' => $school->code,
            'name' => $school->name,
            'can_customize_background' => SchoolAccess::canCustomizeBackground($request->user(), School::findOrFail($school->id)),
            'is_guardian' => in_array($school->membership_id, $guardianMemberships, true),
            'modules' => ($modules->get($school->id) ?? collect())
                ->filter(fn (object $module): bool => in_array($school->membership_id, $administratorMemberships, true) || ($module->module_key === 'enrollment' && in_array($school->membership_id, $leadershipMemberships, true)) || ($module->module_key === 'documents' && in_array($school->membership_id, $guardianMemberships, true)))
                ->filter(fn (object $module): bool => $module->module_key !== 'school-users' || ($modules->get($school->id) ?? collect())->contains('module_key', 'directory'))
                ->map(fn (object $module): array => ['key' => $module->module_key, 'name' => $module->name])
                ->values()->all(),
        ]);

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }
}
