<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PreEnrollmentCourseChange
{
    public function change(ConnectionInterface $db, string $key, string $year, string $source, string $destination, int $revision, string $actor, ?string $ip): array
    {
        return $db->transaction(function () use ($db, $key, $year, $source, $destination, $revision, $actor, $ip): array {
            $academicYear = $db->table('gestion_academic_years')->where('academic_year_key', $year)->lockForUpdate()->first();
            if (! $academicYear || ! in_array($academicYear->status, ['preparation', 'active'], true)) {
                throw ValidationException::withMessages(['academic_year_key' => 'El año escolar no está disponible.']);
            }
            PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->where('academic_year_key', $year)->lockForUpdate()->first();
            if (! $pre) {
                abort(404, 'La prematrícula no está disponible.');
            }
            if ($pre->course_key !== $source || (int) $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $key)->max('revision_number') !== $revision) {
                abort(409, 'La ficha o su curso cambió. Actualiza la lista antes de continuar.');
            }
            if (! in_array($pre->status, ['pending', 'in_review'], true) || $pre->formalized_enrollment_key !== null) {
                throw ValidationException::withMessages(['pre_enrollment' => 'Solo se puede cambiar una prematrícula activa sin formalizar.']);
            }
            $course = $db->table('gestion_courses')->where('course_key', $destination)->where('academic_year_key', $year)->lockForUpdate()->first();
            $name = mb_strtolower(str_replace(['í', 'Í', '-', ' '], ['i', 'i', '', ''], $course->name ?? ''));
            if (! $course || $course->status !== 'active' || $source === $destination || strtolower(trim($course->grade_code ?? '')) === 'nt1' || str_contains($name, 'prekinder')) {
                throw ValidationException::withMessages(['course_key' => 'Selecciona otro curso activo del mismo año, distinto de prekínder.']);
            }
            $now = now();
            $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->update(['course_key' => $destination, 'updated_at' => $now]);
            $db->table('gestion_pre_enrollment_events')->insert(['pre_event_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'event_code' => 'course_changed', 'actor_platform_user_uuid' => $actor, 'occurred_at' => $now]);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'pre_enrollment.course_changed', 'target_type' => 'pre_enrollment', 'target_key' => $key, 'metadata_json' => json_encode(['from_course' => $source, 'to_course' => $destination, 'revision_number' => $revision], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => $now]);

            return ['pre_enrollment_key' => $key, 'course_key' => $destination];
        });
    }
}
