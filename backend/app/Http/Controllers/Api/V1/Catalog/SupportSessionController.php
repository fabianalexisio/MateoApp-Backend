<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\CatalogAudit;
use App\Http\Controllers\Controller;
use App\Models\School;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportSessionController extends Controller
{
    public function index(): JsonResponse
    {
        $sessions = DB::table('support_sessions')
            ->join('schools', 'schools.id', '=', 'support_sessions.school_id')
            ->join('users', 'users.id', '=', 'support_sessions.actor_user_id')
            ->select([
                'support_sessions.id', 'schools.uuid as school_uuid', 'users.uuid as actor_uuid',
                'support_sessions.access_mode', 'support_sessions.reason', 'support_sessions.started_at',
                'support_sessions.expires_at', 'support_sessions.ended_at',
            ])
            ->orderByDesc('support_sessions.id')
            ->paginate(20);

        return response()->json($sessions);
    }

    public function store(Request $request, CatalogAudit $audit): JsonResponse
    {
        $data = $request->validate([
            'school_uuid' => ['required', 'uuid', 'exists:schools,uuid'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'access_mode' => ['sometimes', 'in:read'],
        ]);
        $school = School::query()->where('uuid', $data['school_uuid'])->firstOrFail();
        $expiresAt = now()->addMinutes(30);

        $sessionId = DB::transaction(function () use ($request, $school, $data, $audit, $expiresAt): int {
            $sessionId = DB::table('support_sessions')->insertGetId([
                'actor_user_id' => $request->user()->id,
                'school_id' => $school->id,
                'access_mode' => 'read',
                'reason' => $data['reason'],
                'started_at' => now(),
                'expires_at' => $expiresAt,
            ]);

            $audit->record('support.session_started', $request->user()->id, $school->id, 'support_session', (string) $sessionId, supportSessionId: $sessionId, ipAddress: $request->ip());

            return $sessionId;
        });

        return response()->json(['data' => ['id' => $sessionId, 'access_mode' => 'read', 'expires_at' => $expiresAt]], 201);
    }

    public function end(Request $request, int $supportSession, CatalogAudit $audit): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $supportSession, $audit): ?string {
            $session = DB::table('support_sessions')->where('id', $supportSession)->lockForUpdate()->first();

            if ($session === null) {
                return 'not_found';
            }

            if ($session->ended_at !== null) {
                return 'already_ended';
            }

            DB::table('support_sessions')->where('id', $session->id)->update(['ended_at' => now()]);
            $audit->record('support.session_ended', $request->user()->id, $session->school_id, 'support_session', (string) $session->id, supportSessionId: $session->id, ipAddress: $request->ip());

            return null;
        });

        if ($result === 'not_found') {
            return response()->json(['message' => 'Sesión no encontrada.'], 404);
        }

        if ($result === 'already_ended') {
            return response()->json(['message' => 'La sesión ya terminó.'], 422);
        }

        return response()->json(['message' => 'Sesión terminada.']);
    }
}
