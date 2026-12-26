<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\PlatformModuleRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PlatformModuleController extends Controller
{
    public function index(PlatformModuleRegistry $registry): JsonResponse
    {
        return response()->json(['data' => $registry->all()->values()]);
    }

    public function history(School $school): JsonResponse
    {
        $events = DB::table('module_installation_events as events')
            ->join('platform_modules as modules', 'modules.id', '=', 'events.platform_module_id')
            ->leftJoin('users as actors', 'actors.id', '=', 'events.actor_user_id')
            ->where('events.school_id', $school->id)
            ->orderByDesc('events.id')
            ->paginate(50, [
                'events.action', 'events.previous_version', 'events.current_version', 'events.reason',
                'events.metadata', 'events.occurred_at', 'modules.module_key', 'modules.name as module_name',
                'actors.uuid as actor_uuid',
            ]);

        return response()->json($events);
    }
}
