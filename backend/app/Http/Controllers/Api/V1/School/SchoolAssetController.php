<?php

namespace App\Http\Controllers\Api\V1\School;

use App\ConsoleAssetStorage;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSchoolAssetRequest;
use App\Models\School;
use App\Models\UserConsoleAsset;
use App\SchoolAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SchoolAssetController extends Controller
{
    public function store(StoreSchoolAssetRequest $request, School $school, string $purpose, ConsoleAssetStorage $assets): JsonResponse
    {
        SchoolAccess::assertMembership($request->user(), $school);
        abort_unless(in_array($purpose, ['avatar', 'background'], true), 404);
        if ($purpose === 'background') {
            abort_unless(SchoolAccess::canCustomizeBackground($request->user(), $school), 403);
        }
        $asset = null;
        try {
            DB::transaction(function () use ($request, $school, $purpose, $assets, &$asset): void {
                $asset = $assets->store($request->user(), $purpose, $request->file('image'), $request->ip(), $school->uuid);
                DB::table('school_user_assets')->insert(['school_id' => $school->id, 'user_id' => $request->user()->id, 'user_console_asset_id' => $asset->id, 'created_at' => now()]);

            });
        } catch (Throwable $exception) {
            if ($asset !== null) {
                Storage::disk($asset->storage_disk)->delete($asset->storage_path);
            }
            report($exception);

            return response()->json(['message' => 'No fue posible guardar la imagen.'], 422);
        }

        return response()->json(['data' => ['id' => $asset->id, 'purpose' => $asset->purpose]], 201)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, School $school, UserConsoleAsset $asset, ConsoleAssetStorage $assets): StreamedResponse
    {
        SchoolAccess::assertMembership($request->user(), $school);
        abort_unless(DB::table('school_user_assets')->where('school_id', $school->id)->where('user_id', $request->user()->id)->where('user_console_asset_id', $asset->id)->exists(), 404);
        $assets->assertOwnedAndActive($asset, $request->user());
        abort_unless(Storage::disk($asset->storage_disk)->exists($asset->storage_path), 404);

        return Storage::disk($asset->storage_disk)->response($asset->storage_path, null, [
            'Cache-Control' => 'private, no-store', 'Content-Disposition' => 'inline',
            'Content-Type' => $asset->content_type, 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
