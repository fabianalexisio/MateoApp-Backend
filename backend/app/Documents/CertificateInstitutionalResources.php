<?php

namespace App\Documents;

use App\InstitutionalLogoStorage;
use App\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class CertificateInstitutionalResources
{
    /** Only call after authorizing document issuance for the school. */
    public function forSchool(School $school): array
    {
        $role = DB::table('school_institutional_roles')->where('school_id', $school->id)->where('role_key', 'direction')->first();
        $revision = $role ? DB::table('school_institutional_role_revisions')->where('school_id', $school->id)
            ->where('role_id', $role->id)->orderByDesc('revision_number')->first() : null;
        if (! $revision || ! $revision->is_active || ! trim((string) $revision->person_name) || ! trim((string) $revision->role_title)) {
            throw ValidationException::withMessages(['resources' => 'Configura el nombre y el cargo de Dirección en recursos institucionales.']);
        }
        $logo = app(InstitutionalLogoStorage::class)->latest($school);
        $paths = ['logo' => $this->path($logo?->storage_path)];
        foreach (['signature' => 'signature_asset_id', 'stamp' => 'stamp_asset_id'] as $kind => $column) {
            $asset = DB::table('school_institutional_role_assets')->where('school_id', $school->id)
                ->where('role_id', $role->id)->where('id', $revision->{$column})->where('kind', $kind)->first();
            $paths[$kind] = $this->path($asset?->storage_path);
        }
        $profile = $school->institutionalProfile()->first(['commune']);
        if (! trim((string) $school->rbd) || ! trim((string) $profile?->commune)) {
            throw ValidationException::withMessages(['resources' => 'Configura el RBD y la comuna del colegio.']);
        }

        return [
            'school' => ['name' => $school->name, 'commune' => $profile->commune, 'rbd' => $school->rbd,
                'person_name' => $revision->person_name, 'role_title' => $revision->role_title],
            'images' => $paths,
            'role_revision' => $revision->revision_number,
        ];
    }

    private function path(?string $path): string
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            throw ValidationException::withMessages(['resources' => 'Configura el logo, la firma y el timbre vigentes del colegio.']);
        }

        return Storage::disk('local')->path($path);
    }
}
