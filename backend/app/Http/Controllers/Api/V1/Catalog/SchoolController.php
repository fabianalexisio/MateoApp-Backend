<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\CatalogAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\SchoolResource;
use App\Models\School;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SchoolController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return SchoolResource::collection(
            School::query()->with('institutionalProfile:id,school_id,commune')->orderBy('name')->paginate(20)
        );
    }

    public function show(School $school): SchoolResource
    {
        return new SchoolResource($school);
    }

    public function store(Request $request, CatalogAudit $audit): SchoolResource
    {
        $request->merge(['slug' => Str::lower(trim((string) $request->input('slug', '')))]);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9_-]+$/', Rule::notIn(['HERRAMIENTAS', 'HORAS-PIE', 'MODULOS', 'ACERCA']), Rule::unique('schools', 'code')],
            'slug' => ['required', 'string', 'max:120', 'alpha_dash:ascii', Rule::unique('schools', 'slug')],
            'name' => ['required', 'string', 'max:150'],
            'country_code' => ['sometimes', 'string', 'size:2', 'in:CL'],
            'rbd' => ['nullable', 'string', 'max:20'],
        ]);

        $school = DB::transaction(function () use ($data, $request, $audit): School {
            $school = School::query()->create($data + ['country_code' => 'CL']);
            $school->status = 'draft';
            $school->save();
            $audit->record('school.created', $request->user()->id, $school->id, 'school', $school->uuid, ipAddress: $request->ip());

            return $school;
        });

        return new SchoolResource($school);
    }

    public function update(Request $request, School $school, CatalogAudit $audit): SchoolResource
    {
        if ($request->has('slug')) {
            $request->merge(['slug' => Str::lower(trim((string) $request->input('slug')))]);
        }

        $data = $request->validate([
            'slug' => ['sometimes', 'string', 'max:120', 'alpha_dash:ascii', Rule::unique('schools', 'slug')->ignore($school->id)],
            'name' => ['sometimes', 'string', 'max:150'],
            'rbd' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        DB::transaction(function () use ($school, $data, $audit, $request): void {
            $school->update($data);
            $audit->record('school.updated', $request->user()->id, $school->id, 'school', $school->uuid, metadata: ['fields' => array_keys($data)], ipAddress: $request->ip());
        });

        return new SchoolResource($school->refresh());
    }

    public function status(Request $request, School $school, CatalogAudit $audit): SchoolResource|JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['provisioning', 'active', 'suspended', 'archived'])]]);
        $transitions = [
            'draft' => ['provisioning', 'archived'],
            'provisioning' => ['active', 'suspended', 'archived'],
            'active' => ['suspended'],
            'suspended' => ['active', 'archived'],
            'archived' => [],
        ];

        $result = DB::transaction(function () use ($school, $data, $transitions, $audit, $request): ?string {
            $school = School::query()->lockForUpdate()->findOrFail($school->id);

            if (! in_array($data['status'], $transitions[$school->status] ?? [], true)) {
                return 'Transición de estado no permitida.';
            }

            if ($data['status'] === 'active') {
                $ready = DB::table('school_databases')
                    ->where('school_id', $school->id)
                    ->whereIn('purpose', ['gestion', 'lcd'])
                    ->where('status', 'ready')
                    ->whereNotNull('last_verified_at')
                    ->count();

                if ($ready !== 2) {
                    return 'Se requieren las BD Gestión y LCD verificadas antes de activar el colegio.';
                }
            }

            $previous = $school->status;
            $school->status = $data['status'];
            $school->save();
            $audit->record('school.status_changed', $request->user()->id, $school->id, 'school', $school->uuid, ['from' => $previous, 'to' => $school->status], ipAddress: $request->ip());

            return null;
        });

        if ($result !== null) {
            return response()->json(['message' => $result], 422);
        }

        return new SchoolResource($school->refresh());
    }
}
