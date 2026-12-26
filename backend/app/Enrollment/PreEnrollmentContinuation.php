<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PreEnrollmentContinuation
{
    public function change(ConnectionInterface $db, string $key, string $year, string $course, int $revision, bool $continues, string $actor, ?string $ip): array
    {
        return $db->transaction(function () use ($db, $key, $year, $course, $revision, $continues, $actor, $ip): array {
            if (! $db->table('gestion_academic_years')->where('academic_year_key', $year)->lockForUpdate()->first(['academic_year_key'])) {
                throw ValidationException::withMessages(['academic_year_key' => 'El año escolar no está disponible.']);
            }
            PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->where('academic_year_key', $year)->where('course_key', $course)->lockForUpdate()->first();
            if (! $pre) {
                abort(404, 'La prematrícula no está disponible en este curso.');
            }
            $latest = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $key)->max('revision_number');
            if ((int) $latest !== $revision) {
                abort(409, 'La ficha cambió. Actualiza la lista antes de continuar.');
            }
            if ($pre->status === 'formalized' || $pre->formalized_enrollment_key !== null) {
                throw ValidationException::withMessages(['pre_enrollment' => 'El estudiante ya tiene una matrícula formalizada. Gestiona su retiro desde Matrícula.']);
            }
            if ((! $continues && $pre->status === 'not_continuing') || ($continues && in_array($pre->status, ['pending', 'in_review'], true))) {
                return ['status' => $pre->status, 'changed' => false];
            }
            if ($continues) {
                if ($pre->status !== 'not_continuing') {
                    abort(409, 'El estado de la prematrícula requiere revisión.');
                }
                $previous = $db->table('gestion_audit_events')->where('action', 'pre_enrollment.marked_not_continuing')
                    ->where('target_type', 'pre_enrollment')->where('target_key', $key)->orderByDesc('occurred_at')->orderByDesc('audit_event_key')->value('metadata_json');
                $metadata = is_string($previous) ? json_decode($previous, true) : null;
                $newStatus = is_array($metadata) ? ($metadata['previous_status'] ?? null) : null;
                if (! in_array($newStatus, ['pending', 'in_review'], true)) {
                    throw ValidationException::withMessages(['pre_enrollment' => 'No se puede recuperar el estado anterior automáticamente.']);
                }
                $action = 'pre_enrollment.reinstated';
                $event = 'reinstated';
            } else {
                if (! in_array($pre->status, ['pending', 'in_review'], true)) {
                    abort(409, 'El estado de la prematrícula requiere revisión.');
                }
                $newStatus = 'not_continuing';
                $action = 'pre_enrollment.marked_not_continuing';
                $event = 'marked_not_continuing';
            }
            $now = now();
            $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->update(['status' => $newStatus, 'updated_at' => $now]);
            $db->table('gestion_pre_enrollment_events')->insert(['pre_event_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'event_code' => $event, 'actor_platform_user_uuid' => $actor, 'occurred_at' => $now]);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => $action, 'target_type' => 'pre_enrollment', 'target_key' => $key, 'metadata_json' => json_encode(['previous_status' => $pre->status, 'new_status' => $newStatus, 'revision_number' => $revision], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => $now]);

            return ['status' => $newStatus, 'changed' => true];
        });
    }
}
