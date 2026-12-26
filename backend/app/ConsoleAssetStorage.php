<?php

namespace App;

use App\Models\User;
use App\Models\UserConsoleAsset;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ConsoleAssetStorage
{
    /** @var array<string, string> */
    private const EXTENSIONS_BY_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * Saves a console image outside the public web root, then records only its
     * metadata in the Catalog. Files are never written to Gestión or LCD.
     */
    public function store(User $user, string $purpose, UploadedFile $image, ?string $ipAddress, ?string $schoolUuid = null): UserConsoleAsset
    {
        $contentType = (string) $image->getMimeType();
        $extension = self::EXTENSIONS_BY_MIME[$contentType] ?? null;
        $dimensions = getimagesize($image->getRealPath());

        if ($extension === null || $dimensions === false) {
            throw new RuntimeException('No fue posible inspeccionar la imagen.');
        }

        $byteSize = $image->getSize();
        $sha256 = hash_file('sha256', $image->getRealPath());

        if (! is_int($byteSize) || ! is_string($sha256)) {
            throw new RuntimeException('No fue posible verificar la imagen.');
        }

        $directory = $schoolUuid === null
            ? sprintf('console-assets/%s/%s', $user->uuid, $purpose)
            : sprintf('school-assets/%s/%s/%s', $schoolUuid, $user->uuid, $purpose);
        $storagePath = $image->storeAs($directory, Str::uuid().'.'.$extension, 'local');

        if (! is_string($storagePath) || $storagePath === '') {
            throw new RuntimeException('No fue posible guardar la imagen privada.');
        }

        try {
            return DB::transaction(function () use ($user, $purpose, $contentType, $ipAddress, $storagePath, $dimensions, $byteSize, $sha256): UserConsoleAsset {
                $asset = new UserConsoleAsset;
                $asset->user_id = $user->id;
                $asset->purpose = $purpose;
                $asset->storage_disk = 'local';
                $asset->storage_path = $storagePath;
                $asset->content_type = $contentType;
                $asset->byte_size = $byteSize;
                $asset->sha256 = $sha256;
                $asset->width = $dimensions[0];
                $asset->height = $dimensions[1];
                $asset->save();

                app(CatalogAudit::class)->record(
                    'console.asset_uploaded',
                    $user->id,
                    targetType: 'user_console_asset',
                    targetId: (string) $asset->id,
                    metadata: [
                        'purpose' => $purpose,
                        'content_type' => $asset->content_type,
                        'byte_size' => $asset->byte_size,
                        'width' => $asset->width,
                        'height' => $asset->height,
                    ],
                    ipAddress: $ipAddress,
                );

                return $asset;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storagePath);

            throw $exception;
        }
    }

    public function delete(UserConsoleAsset $asset, User $user, ?string $ipAddress): void
    {
        $this->assertOwnedAndActive($asset, $user);

        if (! Storage::disk($asset->storage_disk)->delete($asset->storage_path)) {
            throw new RuntimeException('No fue posible eliminar la imagen privada.');
        }

        DB::transaction(function () use ($asset, $user, $ipAddress): void {
            $asset->deleted_at = now();
            $asset->save();

            app(CatalogAudit::class)->record(
                'console.asset_deleted',
                $user->id,
                targetType: 'user_console_asset',
                targetId: (string) $asset->id,
                metadata: ['purpose' => $asset->purpose],
                ipAddress: $ipAddress,
            );
        });
    }

    public function assertOwnedAndActive(UserConsoleAsset $asset, User $user): void
    {
        abort_if($asset->user_id !== $user->id || $asset->deleted_at !== null, 404);
    }
}
