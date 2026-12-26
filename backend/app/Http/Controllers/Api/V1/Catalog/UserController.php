<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\CatalogAudit;
use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogUserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return CatalogUserResource::collection(User::query()->orderBy('name')->paginate(20));
    }

    public function store(Request $request, CatalogAudit $audit): CatalogUserResource
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email', '')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')],
            'password' => ['required', 'confirmed', Password::min(14)->mixedCase()->numbers()->symbols()],
        ]);

        $user = DB::transaction(function () use ($data, $request, $audit): User {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
                'password' => $data['password'],
            ]);
            $user->status = 'active';
            $user->save();
            $audit->record('user.created', $request->user()->id, targetType: 'user', targetId: $user->uuid, ipAddress: $request->ip());

            return $user;
        });

        return new CatalogUserResource($user);
    }

    public function status(Request $request, User $user, CatalogAudit $audit): CatalogUserResource|JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'disabled'])]]);

        if ($user->id === $request->user()->id && $data['status'] === 'disabled') {
            return response()->json(['message' => 'No puede deshabilitar su propia cuenta.'], 422);
        }

        if ($user->hasPlatformRole('superadmin') && $data['status'] === 'disabled') {
            return response()->json(['message' => 'Una cuenta de superadministrador no se deshabilita por la API.'], 422);
        }

        DB::transaction(function () use ($user, $data, $request, $audit): void {
            $previous = $user->status;
            $user->status = $data['status'];
            $user->save();
            $audit->record('user.status_changed', $request->user()->id, targetType: 'user', targetId: $user->uuid, metadata: ['from' => $previous, 'to' => $user->status], ipAddress: $request->ip());
        });

        return new CatalogUserResource($user->refresh());
    }

    public function grantSuperadmin(Request $request, User $user, CatalogAudit $audit): JsonResponse
    {
        $request->validate(['current_password' => ['required', 'string']]);

        if (! Hash::check((string) $request->input('current_password'), $request->user()->password)) {
            throw ValidationException::withMessages(['current_password' => 'Contraseña incorrecta.']);
        }

        if ($user->status !== 'active') {
            return response()->json(['message' => 'La cuenta de destino debe estar activa.'], 422);
        }

        $inserted = DB::transaction(function () use ($request, $user, $audit): int {
            $inserted = DB::table('platform_role_assignments')->insertOrIgnore([
                'user_id' => $user->id,
                'role_key' => 'superadmin',
                'granted_by_user_id' => $request->user()->id,
                'granted_at' => now(),
            ]);

            if ($inserted > 0) {
                $audit->record('platform.superadmin_granted', $request->user()->id, targetType: 'user', targetId: $user->uuid, ipAddress: $request->ip());
            }

            return $inserted;
        });

        return response()->json(['message' => $inserted > 0 ? 'Permiso concedido.' : 'La cuenta ya tenía el permiso.']);
    }

    public function audit(Request $request): JsonResponse
    {
        $request->validate(['school_uuid' => ['sometimes', 'uuid']]);

        $events = DB::table('audit_events')
            ->select(['action', 'target_type', 'target_id', 'metadata', 'occurred_at'])
            ->when($request->query('school_uuid'), function ($query, $schoolUuid): void {
                $query->whereIn('school_id', DB::table('schools')->select('id')->where('uuid', $schoolUuid));
            })
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($events);
    }
}
