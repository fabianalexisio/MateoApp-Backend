<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreConsoleAssetRequest;
use App\InstitutionalLogoStorage;
use App\Models\School;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SchoolInstitutionalLogoController extends Controller
{
    public function show(School $school, InstitutionalLogoStorage $logos): StreamedResponse|Response
    {
        $logo = $logos->latest($school);
        if (! $logo) {
            return response()->noContent(204, ['Cache-Control' => 'private, no-store']);
        }
        abort_unless(Storage::disk('local')->exists($logo->storage_path), 404);

        return Storage::disk('local')->response($logo->storage_path, null, [
            'Cache-Control' => 'private, no-store', 'Content-Type' => $logo->content_type,
            'Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(StoreConsoleAssetRequest $request, School $school, InstitutionalLogoStorage $logos): JsonResponse
    {
        $logos->store($school, $request->user(), $request->file('image'), $request->ip());

        return response()->json(['message' => 'Logo guardado.'], 201);
    }
}
