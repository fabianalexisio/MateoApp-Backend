<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Records an administrator's confirmation without asserting guardian consent. */
final class AdminPreEnrollmentConfirmation
{
    public function confirm(ConnectionInterface $db, string $key, string $year, string $course, int $revision, string $actor, ?string $ip): array
    {
        return $db->transaction(function () use ($db, $key, $year, $course, $revision, $actor, $ip): array {
            if (! $db->table('gestion_academic_years')->where('academic_year_key', $year)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['academic_year_key' => 'El año escolar no está disponible.']);
            }
            PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->where('academic_year_key', $year)->where('course_key', $course)->lockForUpdate()->first();
            if (! $pre) {
                abort(404, 'La prematrícula no está disponible en este curso.');
            }
            if (! in_array($pre->status, ['pending', 'in_review'], true) || $pre->formalized_enrollment_key !== null) {
                abort(409, 'La prematrícula no está disponible para confirmar.');
            }
            $latest = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $key)->max('revision_number');
            if ((int) $latest !== $revision) {
                abort(409, 'La ficha cambió. Actualiza la lista antes de confirmar.');
            }
            if ($db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $key)->exists()) {
                abort(409, 'La prematrícula ya fue confirmada.');
            }
            $now = now();
            $db->table('gestion_pre_enrollment_confirmations')->insert([
                'pre_confirmation_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'revision_number' => $revision,
                'guardian_account_link_key' => null, 'student_guardian_key' => null, 'pre_guardian_link_key' => null,
                'confirmed_by_platform_user_uuid' => $actor, 'confirmed_at' => $now,
            ]);
            $db->table('gestion_pre_enrollment_events')->insert(['pre_event_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'event_code' => 'admin_confirmed', 'actor_platform_user_uuid' => $actor, 'occurred_at' => $now]);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'pre_enrollment.admin_confirmed', 'target_type' => 'pre_enrollment', 'target_key' => $key, 'metadata_json' => json_encode(['revision_number' => $revision, 'academic_year_key' => $year, 'course_key' => $course], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => $now]);

            return ['confirmed' => true, 'revision_number' => $revision];
        });
    }
}
