<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateUserAvatarProfileRequest;
use App\UserAvatarProfileService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserAvatarProfileController extends Controller
{
    public function show(Request $request, UserAvatarProfileService $avatars): JsonResponse
    {
        return response()->json([
            'data' => $avatars->payload($avatars->profileFor($request->user())),
        ]);
    }

    public function update(
        UpdateUserAvatarProfileRequest $request,
        UserAvatarProfileService $avatars,
    ): JsonResponse {
        try {
            $profile = $avatars->update($request->user(), $request->validated(), $request->ip());
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $avatars->payload($profile)]);
    }
}
