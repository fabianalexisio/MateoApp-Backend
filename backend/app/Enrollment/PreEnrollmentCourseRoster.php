<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/** Read only the identity and progress of candidates in one school's course. */
final class PreEnrollmentCourseRoster
{
    public function __construct(private readonly PreEnrollmentCipher $cipher) {}

    public function read(ConnectionInterface $db, string $school, string $year, string $course, int $page, bool $notContinuing = false): array
    {
        if (! $db->table('gestion_courses')->where('academic_year_key', $year)->where('course_key', $course)->exists()) {
            throw ValidationException::withMessages(['course_key' => 'Selecciona un curso del año escolar.']);
        }
        $query = $db->table('gestion_pre_enrollments as p')
            ->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
            ->where('p.academic_year_key', $year)->where('p.course_key', $course)
            ->when($notContinuing, fn ($q) => $q->where('p.status', 'not_continuing'), fn ($q) => $q->where('p.status', '!=', 'not_continuing'))
            ->where('p.status', '!=', 'formalized')->whereNull('p.formalized_enrollment_key')
            ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)');
        $total = (clone $query)->count();
        $rows = $query->orderBy('p.pre_enrollment_key')->forPage($page, 100)->get([
            'p.pre_enrollment_key', 'p.status', 'p.formalized_enrollment_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version',
        ]);
        $records = [];
        foreach ($rows as $row) {
            $payload = $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $row->pre_enrollment_key, (int) $row->revision_number, $row->encryption_key_version);
            $confirmed = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $row->pre_enrollment_key)->where('revision_number', $row->revision_number)->exists();
            $profile = is_array($payload['profile'] ?? null) ? $payload['profile'] : [];
            $declaredSex = is_string($profile['declared_sex'] ?? null) ? strtoupper(trim($profile['declared_sex'])) : '';
            $records[] = [
                'pre_enrollment_key' => $row->pre_enrollment_key, 'revision_number' => (int) $row->revision_number,
                'given_names' => $payload['given_names'] ?? '', 'paternal_surname' => $payload['paternal_surname'] ?? '',
                'maternal_surname' => $payload['maternal_surname'] ?? '', 'document_type' => $payload['document_type'] ?? '',
                'document_number' => $payload['document_number'] ?? '', 'status' => $row->status,
                'declared_sex' => in_array($declaredSex, ['F', 'M', 'X'], true) ? $declaredSex : '',
                'confirmed' => $confirmed, 'formalized' => $row->status === 'formalized' && $row->formalized_enrollment_key !== null,
            ];
        }

        return ['records' => $records, 'page' => $page, 'last_page' => max(1, (int) ceil($total / 100)), 'total' => $total];
    }
}
