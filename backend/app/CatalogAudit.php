<?php

namespace App;

use Illuminate\Support\Facades\DB;

class CatalogAudit
{
    /** @param array<string, mixed> $metadata */
    public function record(
        string $action,
        ?int $actorUserId,
        ?int $schoolId = null,
        ?string $targetType = null,
        ?string $targetId = null,
        array $metadata = [],
        ?int $supportSessionId = null,
        ?string $ipAddress = null,
    ): void {
        DB::table('audit_events')->insert([
            'actor_user_id' => $actorUserId,
            'school_id' => $schoolId,
            'support_session_id' => $supportSessionId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            'ip_address' => $ipAddress,
            'occurred_at' => now(),
        ]);
    }
}
