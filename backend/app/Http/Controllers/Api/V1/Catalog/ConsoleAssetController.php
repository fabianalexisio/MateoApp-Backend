<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\ConsoleAssetStorage;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreConsoleAssetRequest;
use App\Models\UserConsoleAsset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ConsoleAssetController extends Controller
{
    /** @var list<string> */
    private const PURPOSES = ['avatar', 'background'];

    public function store(StoreConsoleAssetRequest $request, string $purpose, ConsoleAssetStorage $assets): JsonResponse
    {
        $this->assertPurpose($purpose);
        $image = $request->file('image');

        if (! $image instanceof UploadedFile) {
            return response()->json(['message' => 'Debes seleccionar una imagen válida.'], 422);
        }

        try {
            $asset = $assets->store($request->user(), $purpose, $image, $request->ip());
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'No fue posible guardar la imagen.'], 422);
        }

        return response()->json(['data' => $this->assetPayload($asset)], 201);
    }

    public function show(Request $request, UserConsoleAsset $consoleAsset, ConsoleAssetStorage $assets): StreamedResponse
    {
        $assets->assertOwnedAndActive($consoleAsset, $request->user());
        abort_unless(Storage::disk($consoleAsset->storage_disk)->exists($consoleAsset->storage_path), 404);

        return Storage::disk($consoleAsset->storage_disk)->response(
            $consoleAsset->storage_path,
            null,
            [
                'Cache-Control' => 'private, no-store',
                'Content-Disposition' => 'inline',
                'Content-Type' => $consoleAsset->content_type,
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function destroy(Request $request, UserConsoleAsset $consoleAsset, ConsoleAssetStorage $assets): JsonResponse
    {
        $assets->assertOwnedAndActive($consoleAsset, $request->user());

        try {
            $assets->delete($consoleAsset, $request->user(), $request->ip());
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'No fue posible eliminar la imagen.'], 422);
        }

        return response()->json(['message' => 'Imagen eliminada.']);
    }

    private function assertPurpose(string $purpose): void
    {
        abort_unless(in_array($purpose, self::PURPOSES, true), 404);
    }

    /**
     * @return array{id: int, purpose: string, content_type: string, byte_size: int, width: int|null, height: int|null}
     */
    private function assetPayload(UserConsoleAsset $asset): array
    {
        return [
            'id' => $asset->id,
            'purpose' => $asset->purpose,
            'content_type' => $asset->content_type,
            'byte_size' => $asset->byte_size,
            'width' => $asset->width,
            'height' => $asset->height,
        ];
    }
}
