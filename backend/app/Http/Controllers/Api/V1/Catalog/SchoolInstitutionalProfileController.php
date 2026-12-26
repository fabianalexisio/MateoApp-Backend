<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\CatalogAudit;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSchoolInstitutionalProfileRequest;
use App\Http\Resources\SchoolInstitutionalProfileResource;
use App\Models\School;
use App\Models\SchoolInstitutionalProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SchoolInstitutionalProfileController extends Controller
{
    public function __construct(private readonly CatalogAudit $audit) {}

    public function show(School $school): JsonResponse
    {
        $profile = $school->institutionalProfile()->first()
            ?? new SchoolInstitutionalProfile(['school_id' => $school->id]);

        return $this->response($profile);
    }

    public function update(UpdateSchoolInstitutionalProfileRequest $request, School $school): JsonResponse
    {
        $profile = DB::transaction(function () use ($request, $school): SchoolInstitutionalProfile {
            /** @var SchoolInstitutionalProfile $profile */
            $profile = $school->institutionalProfile()->firstOrNew();

            if (! $profile->exists) {
                $profile->school()->associate($school);
            }

            $validated = $request->validated();
            $changedFields = [];

            foreach ($validated as $field => $value) {
                if ($profile->getAttribute($field) !== $value) {
                    $changedFields[] = $field;
                }
            }

            if ($changedFields !== []) {
                $profile->fill($validated);
                $profile->save();

                $this->audit->record(
                    action: 'school.institutional_profile.updated',
                    actorUserId: $request->user()->id,
                    schoolId: $school->id,
                    targetType: 'school_institutional_profile',
                    targetId: (string) $profile->id,
                    metadata: ['changed_fields' => $changedFields],
                    ipAddress: $request->ip(),
                );
            }

            return $profile;
        });

        return $this->response($profile);
    }

    private function response(SchoolInstitutionalProfile $profile): JsonResponse
    {
        return response()->json([
            'data' => new SchoolInstitutionalProfileResource($profile),
            'options' => [
                'dependencies' => $this->optionList('dependencies'),
                'maintainer_types' => $this->optionList('maintainer_types'),
                'regions' => $this->optionList('regions'),
            ],
        ]);
    }

    /** @return list<array{value: string, label: string}> */
    private function optionList(string $key): array
    {
        $options = [];

        foreach (config("chile-school-profile.{$key}", []) as $value => $label) {
            $options[] = ['value' => (string) $value, 'label' => (string) $label];
        }

        return $options;
    }
}
