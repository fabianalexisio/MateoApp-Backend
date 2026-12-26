<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\CatalogAudit;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class SessionController extends Controller
{
    public function csrf(): JsonResponse
    {
        return response()->json(['csrf_token' => csrf_token()]);
    }

    public function login(Request $request, CatalogAudit $audit): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string'],
        ]);

        $identifier = Str::lower(trim($credentials['email']));
        unset($credentials['email']);
        $credentials[str_contains($identifier, '@') ? 'email' : 'username'] = $identifier;
        $credentials['status'] = 'active';

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['email' => 'Credenciales inválidas.']);
        }

        $request->session()->regenerate();
        // Mark the session immediately, including the interval before the next
        // authenticated request, so a later password reset invalidates it.
        $request->session()->put('password_hash_'.Auth::getDefaultDriver(), Auth::guard()->hashPasswordForCookie($request->user()->getAuthPassword()));

        $audit->record('auth.login', $request->user()->id, targetType: 'user', targetId: $request->user()->uuid, ipAddress: $request->ip());

        return $this->me($request);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->status !== 'active') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'Cuenta deshabilitada.'], 403);
        }

        return response()->json(['data' => [
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'username' => $user->username,
            'is_platform_superadmin' => $user->hasPlatformRole('superadmin'),
        ]]);
    }

    public function logout(Request $request, CatalogAudit $audit): JsonResponse
    {
        $audit->record('auth.logout', $request->user()->id, targetType: 'user', targetId: $request->user()->uuid, ipAddress: $request->ip());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function changePassword(Request $request, CatalogAudit $audit): JsonResponse
    {
        if ($request->user()->status !== 'active') {
            return response()->json(['message' => 'Cuenta deshabilitada.'], 403);
        }

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(14)->mixedCase()->numbers()->symbols()],
        ]);

        if (! Hash::check($data['current_password'], $request->user()->password)) {
            throw ValidationException::withMessages(['current_password' => 'Contraseña actual incorrecta.']);
        }

        DB::transaction(function () use ($request, $data, $audit): void {
            $request->user()->update(['password' => $data['password']]);
            $audit->record('user.password_changed', $request->user()->id, targetType: 'user', targetId: $request->user()->uuid, ipAddress: $request->ip());
        });

        $request->session()->regenerate();

        return response()->json(['message' => 'Contraseña actualizada.']);
    }
}
