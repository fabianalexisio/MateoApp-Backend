<?php

namespace App;

use App\Models\School;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Versioned institutional assets belong to the school, not to the uploader. */
final class InstitutionalLogoStorage
{
    public function store(School $school, User $actor, UploadedFile $image, ?string $ip): void
    {
        $mime = (string) $image->getMimeType();
        $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime] ?? null;
        $size = getimagesize($image->getRealPath());
        $hash = hash_file('sha256', $image->getRealPath());
        if (! $extension || ! $size || ! $hash) {
            throw new RuntimeException('Imagen no válida.');
        }
        $uuid = (string) Str::uuid();
        $path = $image->storeAs('institutional-logos/'.$school->uuid, $uuid.'.'.$extension, 'local');
        if (! is_string($path) || $path === '') {
            throw new RuntimeException('No se pudo guardar el logo.');
        }
        try {
            DB::transaction(function () use ($school, $actor, $image, $ip, $mime, $size, $hash, $uuid, $path): void {
                DB::table('schools')->where('id', $school->id)->lockForUpdate()->first();
                DB::table('school_institutional_logos')->insert([
                    'school_id' => $school->id, 'asset_uuid' => $uuid, 'storage_path' => $path,
                    'content_type' => $mime, 'byte_size' => $image->getSize(), 'width' => $size[0], 'height' => $size[1],
                    'sha256' => $hash, 'uploaded_by' => $actor->id, 'created_at' => now(),
                ]);
                app(CatalogAudit::class)->record('school.institutional_logo.uploaded', $actor->id, $school->id, 'school', $school->uuid, ['asset_uuid' => $uuid], ipAddress: $ip);
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    /** Caller must first authorize the school and operation. */
    public function latest(School $school): ?object
    {
        return DB::table('school_institutional_logos')->where('school_id', $school->id)->orderByDesc('id')->first();
    }
}
