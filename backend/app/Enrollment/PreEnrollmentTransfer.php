<?php

namespace App\Enrollment;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Internal operation. The caller must authorize school administration and sensitive sections. */
final class PreEnrollmentTransfer
{
    public function __construct(private readonly PreEnrollmentCipher $cipher, private readonly PreEnrollmentGuardianTransfer $guardians, private readonly PreEnrollmentSensitiveTransfer $sensitive) {}

    public function commit(ConnectionInterface $db, string $school, string $actor, string $year, ?string $course, string $today, ?string $ip, bool $allowHealth, bool $allowDeclarations, string $expectedFingerprint): array
    {
        return $db->transaction(function () use ($db, $school, $actor, $year, $course, $today, $ip, $allowHealth, $allowDeclarations, $expectedFingerprint): array {
            $installation = $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
            if (! $installation || ! hash_equals((string) $installation->school_uuid, $school)) {
                throw ValidationException::withMessages(['school' => 'La instalación no corresponde al colegio.']);
            }
            $timezone = $installation->timezone ?: 'America/Santiago';
            if (! in_array($timezone, timezone_identifiers_list(), true)) {
                throw ValidationException::withMessages(['school' => 'La zona horaria no es válida.']);
            }
            $db->table('gestion_academic_years')->where('academic_year_key', $year)->lockForUpdate()->first();
            PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
            $courseRows = $db->table('gestion_courses')->where('academic_year_key', $year)->orderBy('course_key')->lockForUpdate()->get();
            $db->table('gestion_pre_enrollments')->where('academic_year_key', $year)->orderBy('pre_enrollment_key')->lockForUpdate()->get();
            $preview = (new PreEnrollmentTransferPreview($this->cipher))->assess($db, $school, $year, $course);
            if ($preview['requires_review']) {
                throw ValidationException::withMessages(['records' => 'Hay fichas que requieren revisión; no se realizó el traspaso.']);
            }
            if (! hash_equals(PreEnrollmentTransferPreview::fingerprint($preview), $expectedFingerprint)) {
                throw ValidationException::withMessages(['records' => 'Las fichas cambiaron; vuelve a revisar el traspaso.']);
            }
            $names = $courseRows->pluck('name', 'course_key')->all();
            $count = 0;
            foreach ($preview['records'] as $item) {
                try {
                    $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $item['pre_enrollment_key'])->first();
                    $revision = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $pre->pre_enrollment_key)->where('revision_number', $item['revision_number'])->first();
                    $snapshot = $this->cipher->decrypt($revision->payload_ciphertext, $revision->payload_sha256, $school, $pre->pre_enrollment_key, (int) $revision->revision_number, $revision->encryption_key_version);
                    $data = (new PreEnrollmentProjection)->prepare($snapshot, $names);
                    $firstConfirmation = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $pre->pre_enrollment_key)->orderBy('revision_number')->value('confirmed_at');
                    if (! $firstConfirmation) {
                        throw ValidationException::withMessages(['records' => 'La confirmación ya no está disponible.']);
                    }
                    $enrolledOn = CarbonImmutable::parse($firstConfirmation, 'UTC')->setTimezone($timezone)->toDateString();
                    if ($enrolledOn > $today) {
                        throw ValidationException::withMessages(['records' => 'La fecha de confirmación requiere revisión.']);
                    }
                    $now = now();
                    $student = $pre->student_key;
                    if ($student) {
                        $person = $db->table('gestion_students')->where('student_key', $student)->lockForUpdate()->value('person_key');
                        $currentPerson = $person ? $db->table('gestion_people')->where('person_key', $person)->lockForUpdate()->first() : null;
                        if (! $currentPerson) {
                            throw ValidationException::withMessages(['records' => 'El estudiante vinculado no está disponible.']);
                        }
                        if (! empty($revision->recorded_at) && ! empty($currentPerson->updated_at) && CarbonImmutable::parse($currentPerson->updated_at)->gt(CarbonImmutable::parse($revision->recorded_at))) {
                            throw ValidationException::withMessages(['records' => 'Los datos del estudiante cambiaron después de la ficha; requieren revisión.']);
                        }
                        $changes = array_filter($data['person'], fn ($value) => $value !== null && $value !== '');
                        $db->table('gestion_people')->where('person_key', $person)->update([...$changes, 'updated_at' => $now]);
                    } else {
                        $person = (string) Str::ulid();
                        $student = (string) Str::ulid();
                        $db->table('gestion_people')->insert(['person_key' => $person, ...$data['person'], 'created_at' => $now, 'updated_at' => $now]);
                        $db->table('gestion_students')->insert(['student_key' => $student, 'person_key' => $person, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                    }
                    $address = $data['address'];
                    if (trim((string) ($address['address_line'] ?? '')) !== '') {
                        $db->table('gestion_person_addresses')->where('person_key', $person)->where('is_primary', true)->update(['is_primary' => false, 'updated_at' => $now]);
                        $db->table('gestion_person_addresses')->insert(['person_address_key' => (string) Str::ulid(), 'person_key' => $person, 'address_type_code' => 'residential', 'address_line' => $address['address_line'], 'commune_code' => $address['commune_code'] ?? null, 'region_code' => $address['region_code'] ?? null, 'country_code' => $address['country_code'] ?? 'CL', 'is_primary' => true, 'effective_from' => $today, 'created_at' => $now, 'updated_at' => $now]);
                    }
                    $enrollment = (string) Str::ulid();
                    $db->table('gestion_enrollments')->insert(['enrollment_key' => $enrollment, 'academic_year_key' => $year, 'course_key' => $pre->course_key, 'student_key' => $student, 'enrolled_on' => $enrolledOn, 'started_on' => $enrolledOn, 'enrollment_kind_code' => 'definitive', 'status' => 'active', 'recorded_by_platform_user_uuid' => $actor, 'created_at' => $now, 'updated_at' => $now]);
                    $db->table('gestion_enrollment_profiles')->insert(['enrollment_key' => $enrollment, ...$data['profile'], 'created_at' => $now, 'updated_at' => $now]);
                    $db->table('gestion_enrollment_course_periods')->insert(['enrollment_course_period_key' => (string) Str::ulid(), 'enrollment_key' => $enrollment, 'course_key' => $pre->course_key, 'effective_from' => $enrolledOn, 'recorded_by_platform_user_uuid' => $actor, 'recorded_at' => $now]);
                    $db->table('gestion_enrollment_status_events')->insert(['enrollment_status_event_key' => (string) Str::ulid(), 'enrollment_key' => $enrollment, 'status_code' => 'active', 'effective_on' => $enrolledOn, 'recorded_by_platform_user_uuid' => $actor, 'recorded_at' => $now]);
                    $this->guardians->copy($db, $pre->pre_enrollment_key, (int) $revision->revision_number, $student, $person, $today, $data['guardians']);
                    $this->sensitive->copy($db, $school, $actor, $pre->pre_enrollment_key, $student, $enrollment, $today, $snapshot, $ip, $allowHealth, $allowDeclarations);
                    $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $pre->pre_enrollment_key)->update(['student_key' => $student, 'status' => 'formalized', 'formalized_enrollment_key' => $enrollment, 'updated_at' => $now]);
                    $db->table('gestion_pre_enrollment_events')->insert(['pre_event_key' => (string) Str::ulid(), 'pre_enrollment_key' => $pre->pre_enrollment_key, 'event_code' => 'formalized', 'actor_platform_user_uuid' => $actor, 'occurred_at' => $now]);
                    $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'pre_enrollment.formalized', 'target_type' => 'pre_enrollment', 'target_key' => $pre->pre_enrollment_key, 'metadata_json' => json_encode(['enrollment_key' => $enrollment, 'revision_number' => $revision->revision_number, 'academic_year_key' => $year, 'course_key' => $pre->course_key], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => $now]);
                    $count++;
                } catch (ValidationException $error) {
                    $reason = collect($error->errors())->flatten()->first() ?: 'La ficha requiere revisión.';
                    throw ValidationException::withMessages(['records' => ($item['student_name'] ?: 'Estudiante').' · '.($item['course_name'] ?: 'Curso').': '.$reason]);
                }
            }

            return ['transferred' => $count];
        });
    }
}
