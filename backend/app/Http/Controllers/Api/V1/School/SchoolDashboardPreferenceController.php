<?php

namespace App\Http\Controllers\Api\V1\School;

use App\Http\Controllers\Api\V1\Catalog\DashboardPreferenceController;
use App\Http\Requests\UpdateSchoolDashboardPreferencesRequest;
use App\Models\School;
use App\SchoolAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class SchoolDashboardPreferenceController extends DashboardPreferenceController
{
    public function showSchool(Request $request, School $school): JsonResponse
    {
        SchoolAccess::assertMembership($request->user(), $school);
        $row = DB::table('school_user_dashboard_preferences')->where('school_id', $school->id)
            ->where('user_id', $request->user()->id)->first();
        $preferences = $row ? json_decode(Crypt::decryptString($row->preferences), true, 512, JSON_THROW_ON_ERROR) : [];

        return response()->json(['data' => ['schema_version' => 2, ...$this->normalizePreferences([], $preferences)]])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateSchool(UpdateSchoolDashboardPreferencesRequest $request, School $school): JsonResponse
    {
        SchoolAccess::assertMembership($request->user(), $school);
        $preferences = $this->normalizePreferences($request->validated(), []);
        if (! SchoolAccess::canCustomizeBackground($request->user(), $school)) {
            $existing = DB::table('school_user_dashboard_preferences')->where('school_id', $school->id)->where('user_id', $request->user()->id)->first();
            $old = $existing ? json_decode(Crypt::decryptString($existing->preferences), true, 512, JSON_THROW_ON_ERROR) : [];
            $old = $this->normalizePreferences([], $old);
            foreach (['background_mode', 'background_asset_id', 'background_uses_light_text'] as $field) {
                if (($preferences['appearance'][$field] ?? null) !== ($old['appearance'][$field] ?? null)) {
                    abort(403, 'No puedes cambiar el fondo.');
                }
            }
        }
        $encrypted = Crypt::encryptString(json_encode($preferences, JSON_THROW_ON_ERROR));
        DB::table('school_user_dashboard_preferences')->upsert(
            [['school_id' => $school->id, 'user_id' => $request->user()->id,
                'preferences' => $encrypted, 'updated_at' => now(), 'created_at' => now()]],
            ['school_id', 'user_id'],
            ['preferences', 'updated_at'],
        );

        return response()->json(['data' => ['schema_version' => 2, ...$preferences]])
            ->header('Cache-Control', 'private, no-store');
    }
}
