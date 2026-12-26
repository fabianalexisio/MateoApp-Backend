<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\CatalogAudit;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreConsoleAssetRequest;
use App\Models\School;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class SchoolInstitutionalRoleController extends Controller
{
    public function index(Request $request, School $school): JsonResponse
    {
        $roles = DB::table('school_institutional_roles')->where('school_id', $school->id)->orderBy('role_key')->get();
        $data = $roles->map(function ($role) use ($school): array {
            $revision = $this->revision($school, $role);

            return $this->present($role, $revision);
        })->all();
        app(CatalogAudit::class)->record('school.institutional_roles.viewed', $request->user()->id, $school->id, 'school', $school->uuid, ipAddress: $request->ip());

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, School $school, string $roleKey): JsonResponse
    {
        $this->validateKey($roleKey);
        $data = $request->validate([
            'role_title' => ['required', 'string', 'max:150', 'regex:/\S/u'],
            'person_name' => ['nullable', 'string', 'max:200'],
            'is_active' => ['required', 'boolean'],
            'revision_number' => ['required', 'integer', 'min:0'],
        ]);
        $result = DB::transaction(function () use ($request, $school, $roleKey, $data): array {
            $this->lockSchool($school);
            $role = $this->role($school, $roleKey);
            $previous = $role ? $this->revision($school, $role) : null;
            $this->requireRevision($previous, (int) $data['revision_number']);
            if (! $role) {
                DB::table('school_institutional_roles')->insertGetId([
                    'school_id' => $school->id, 'role_uuid' => (string) Str::uuid(), 'role_key' => $roleKey,
                    'created_at' => now(), 'created_by' => $request->user()->id,
                ]);
                $role = $this->role($school, $roleKey);
            }
            $name = isset($data['person_name']) ? trim($data['person_name']) : null;
            $name = $name === '' ? null : $name;
            $changedPerson = ($previous->person_name ?? null) !== $name;
            $revision = $this->appendRevision($school, $role, $previous, $request, [
                'role_title' => trim($data['role_title']), 'person_name' => $name,
                'is_active' => (bool) $data['is_active'],
                'signature_asset_id' => $changedPerson ? null : ($previous->signature_asset_id ?? null),
                'stamp_asset_id' => $changedPerson ? null : ($previous->stamp_asset_id ?? null),
            ], 'school.institutional_role.updated');

            return $this->present($role, $revision);
        });

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function storeAsset(StoreConsoleAssetRequest $request, School $school, string $roleKey, string $kind): JsonResponse
    {
        $this->validateKind($kind);
        $this->validateKey($roleKey);
        $data = $request->validate(['revision_number' => ['required', 'integer', 'min:1']]);
        $image = $request->file('image');
        $mime = (string) $image->getMimeType();
        $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime] ?? null;
        $size = getimagesize($image->getRealPath());
        $hash = hash_file('sha256', $image->getRealPath());
        abort_unless($extension && $size && $hash, 422, 'Imagen no válida.');
        $uuid = (string) Str::uuid();
        $path = $image->storeAs('institutional-role-assets/'.$school->uuid, $uuid.'.'.$extension, 'local');
        if (! is_string($path) || $path === '') {
            abort(500, 'No se pudo guardar la imagen.');
        }
        try {
            $result = DB::transaction(function () use ($request, $school, $roleKey, $kind, $data, $image, $mime, $size, $hash, $uuid, $path): array {
                $this->lockSchool($school);
                $role = $this->role($school, $roleKey);
                abort_unless($role, 404);
                $previous = $this->revision($school, $role);
                $this->requireRevision($previous, (int) $data['revision_number']);
                abort_unless($previous && $previous->is_active, 422, 'El cargo debe estar activo.');
                if ($kind === 'signature' && ! $previous->person_name) {
                    abort(422, 'Registra primero el nombre de la persona.');
                }
                $assetId = DB::table('school_institutional_role_assets')->insertGetId([
                    'school_id' => $school->id, 'role_id' => $role->id, 'asset_uuid' => $uuid, 'kind' => $kind,
                    'storage_path' => $path, 'content_type' => $mime, 'byte_size' => $image->getSize(),
                    'width' => $size[0], 'height' => $size[1], 'sha256' => $hash,
                    'uploaded_by' => $request->user()->id, 'created_at' => now(),
                ]);
                $revision = $this->appendRevision($school, $role, $previous, $request, [
                    'role_title' => $previous->role_title, 'person_name' => $previous->person_name, 'is_active' => $previous->is_active,
                    'signature_asset_id' => $kind === 'signature' ? $assetId : $previous->signature_asset_id,
                    'stamp_asset_id' => $kind === 'stamp' ? $assetId : $previous->stamp_asset_id,
                ], 'school.institutional_role.asset_uploaded', ['kind' => $kind, 'asset_uuid' => $uuid]);

                return $this->present($role, $revision);
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return response()->json(['data' => $result], 201)->header('Cache-Control', 'private, no-store');
    }

    public function showAsset(Request $request, School $school, string $roleKey, string $kind): Response
    {
        $this->validateKey($roleKey);
        $this->validateKind($kind);
        $role = $this->role($school, $roleKey);
        abort_unless($role, 404);
        $revision = $this->revision($school, $role);
        $assetId = $kind === 'signature' ? ($revision->signature_asset_id ?? null) : ($revision->stamp_asset_id ?? null);
        if (! $assetId || ! $revision->is_active) {
            return response()->noContent(204, ['Cache-Control' => 'private, no-store']);
        }
        $asset = DB::table('school_institutional_role_assets')->where('school_id', $school->id)->where('role_id', $role->id)
            ->where('id', $assetId)->where('kind', $kind)->first();
        abort_unless($asset && Storage::disk('local')->exists($asset->storage_path), 404);
        app(CatalogAudit::class)->record('school.institutional_role.asset_viewed', $request->user()->id, $school->id,
            'institutional_role', $role->role_uuid, ['kind' => $kind, 'asset_uuid' => $asset->asset_uuid], ipAddress: $request->ip());

        return Storage::disk('local')->response($asset->storage_path, null, [
            'Cache-Control' => 'private, no-store', 'Content-Type' => $asset->content_type,
            'Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function removeAsset(Request $request, School $school, string $roleKey, string $kind): JsonResponse
    {
        $this->validateKey($roleKey);
        $this->validateKind($kind);
        $data = $request->validate(['revision_number' => ['required', 'integer', 'min:1']]);
        $result = DB::transaction(function () use ($request, $school, $roleKey, $kind, $data): array {
            $this->lockSchool($school);
            $role = $this->role($school, $roleKey);
            abort_unless($role, 404);
            $previous = $this->revision($school, $role);
            $this->requireRevision($previous, (int) $data['revision_number']);
            abort_unless($previous, 404);
            $revision = $this->appendRevision($school, $role, $previous, $request, [
                'role_title' => $previous->role_title, 'person_name' => $previous->person_name, 'is_active' => $previous->is_active,
                'signature_asset_id' => $kind === 'signature' ? null : $previous->signature_asset_id,
                'stamp_asset_id' => $kind === 'stamp' ? null : $previous->stamp_asset_id,
            ], 'school.institutional_role.asset_removed', ['kind' => $kind]);

            return $this->present($role, $revision);
        });

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    private function validateKey(string $key): void
    {
        abort_unless((bool) preg_match('/\A[a-z][a-z0-9_-]{0,79}\z/D', $key), 404);
    }

    private function validateKind(string $kind): void
    {
        abort_unless(in_array($kind, ['signature', 'stamp'], true), 404);
    }

    private function lockSchool(School $school): void
    {
        DB::table('schools')->where('id', $school->id)->lockForUpdate()->first();
    }

    private function role(School $school, string $key): ?object
    {
        return DB::table('school_institutional_roles')->where('school_id', $school->id)->where('role_key', $key)->first();
    }

    private function revision(School $school, object $role): ?object
    {
        return DB::table('school_institutional_role_revisions')->where('school_id', $school->id)->where('role_id', $role->id)->orderByDesc('revision_number')->first();
    }

    private function requireRevision(?object $previous, int $expected): void
    {
        abort_unless((int) ($previous->revision_number ?? 0) === $expected, 409, 'El cargo fue modificado. Actualiza los datos antes de continuar.');
    }

    private function appendRevision(School $school, object $role, ?object $previous, Request $request, array $fields, string $action, array $metadata = []): object
    {
        $number = (int) ($previous->revision_number ?? 0) + 1;
        $id = DB::table('school_institutional_role_revisions')->insertGetId(array_merge($fields, [
            'school_id' => $school->id, 'role_id' => $role->id, 'revision_number' => $number,
            'created_by' => $request->user()->id, 'created_at' => now(),
        ]));
        app(CatalogAudit::class)->record($action, $request->user()->id, $school->id, 'institutional_role', $role->role_uuid,
            array_merge(['revision_number' => $number], $metadata), ipAddress: $request->ip());

        return DB::table('school_institutional_role_revisions')->where('id', $id)->first();
    }

    private function present(object $role, ?object $revision): array
    {
        return [
            'role_key' => $role->role_key, 'role_uuid' => $role->role_uuid,
            'revision_number' => (int) ($revision->revision_number ?? 0), 'role_title' => $revision->role_title ?? '',
            'person_name' => $revision->person_name ?? null, 'is_active' => (bool) ($revision->is_active ?? false),
            'has_signature' => ! empty($revision->signature_asset_id), 'has_stamp' => ! empty($revision->stamp_asset_id),
        ];
    }
}
