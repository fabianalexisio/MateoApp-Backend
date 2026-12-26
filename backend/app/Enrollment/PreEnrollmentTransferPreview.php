<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/** Read-only assessment; the final transfer must revalidate everything under locks. */
final class PreEnrollmentTransferPreview
{
    public function __construct(private readonly PreEnrollmentCipher $cipher) {}

    public function assess(ConnectionInterface $db, string $school, string $year, ?string $course = null): array
    {
        $academicYear = $db->table('gestion_academic_years')->where('academic_year_key', $year)->first();
        if (! $academicYear || ! in_array($academicYear->status, ['preparation', 'active'], true)) {
            throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar abierto.']);
        }
        $courses = $db->table('gestion_courses')->where('academic_year_key', $year)->get()->keyBy('course_key');
        if ($course !== null && ! $courses->has($course)) {
            throw ValidationException::withMessages(['course_key' => 'Selecciona un curso del año escolar.']);
        }
        $query = $db->table('gestion_pre_enrollments as p')
            ->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
            ->where('p.academic_year_key', $year)->whereIn('p.status', ['pending', 'in_review'])->whereNull('p.formalized_enrollment_key')
            ->when($course !== null, fn ($q) => $q->where('p.course_key', $course))
            ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('gestion_pre_enrollment_confirmations as c')->whereColumn('c.pre_enrollment_key', 'p.pre_enrollment_key')->whereColumn('c.revision_number', 'r.revision_number'));
        $rows = $query->orderBy('p.course_key')->orderBy('p.pre_enrollment_key')->limit(5001)->get(['p.pre_enrollment_key', 'p.student_key', 'p.course_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
        if ($rows->count() > 5000) {
            throw ValidationException::withMessages(['records' => 'Hay demasiadas fichas para revisar en una operación.']);
        }
        $occupied = $db->table('gestion_enrollments')->where('academic_year_key', $year)->whereIn('status', ['active', 'enrolled'])->selectRaw('course_key, COUNT(*) AS count')->groupBy('course_key')->pluck('count', 'course_key');
        $people = $db->table('gestion_people')->whereNotNull('document_type')->whereNotNull('document_number')->get(['person_key', 'document_type', 'document_number']);
        $identities = [];
        foreach ($people as $person) {
            $identity = $this->identity($person->document_type, $person->document_number);
            if ($identity !== '') {
                $identities[$identity][] = $person->person_key;
            }
        }
        $records = [];
        $claims = [];
        foreach ($rows as $row) {
            $payload = $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $row->pre_enrollment_key, (int) $row->revision_number, $row->encryption_key_version);
            $issues = [];
            $target = $courses->get($row->course_key);
            if (! $target || $target->status !== 'active') {
                $issues[] = 'El curso no está disponible.';
            }
            if (trim((string) ($payload['given_names'] ?? '')) === '') {
                $issues[] = 'Falta el nombre del estudiante.';
            }
            $identity = $this->identity($payload['document_type'] ?? null, $payload['document_number'] ?? null);
            if (($payload['document_type'] ?? null) && ! ($payload['document_number'] ?? null) || ! ($payload['document_type'] ?? null) && ($payload['document_number'] ?? null)) {
                $issues[] = 'El tipo y número de documento requieren revisión.';
            }
            $student = $row->student_key;
            $personKey = '';
            if ($student) {
                $linked = $db->table('gestion_students')->where('student_key', $student)->first(['person_key']);
                if ($linked) {
                    $personKey = (string) $linked->person_key;
                }
                if (! $linked) {
                    $issues[] = 'El estudiante vinculado ya no existe.';
                } elseif ($identity !== '' && ! in_array($linked->person_key, $identities[$identity] ?? [], true)) {
                    $issues[] = 'El documento no coincide con el estudiante vinculado.';
                }
                if ($db->table('gestion_enrollments')->where('academic_year_key', $year)->where('student_key', $student)->exists()) {
                    $issues[] = 'El estudiante ya tiene una matrícula en el año.';
                }
            } elseif ($identity !== '' && isset($identities[$identity])) {
                $issues[] = 'La identidad coincide con una persona existente y requiere conciliación.';
            }
            $guardianIdentities = [];
            try {
                $courseNames = $courses->mapWithKeys(fn ($item) => [$item->course_key => (string) ($item->name ?? '')])->all();
                $prepared = (new PreEnrollmentProjection)->prepare($payload, $courseNames);
                foreach ($prepared['guardians'] as $guardian) {
                    $guardianIdentities[] = (new PreEnrollmentGuardianResolution)->resolve($db, $row->pre_enrollment_key, (int) $row->revision_number, $guardian, $personKey);
                }
            } catch (ValidationException $exception) {
                $issues[] = (string) (collect($exception->errors())->flatten()->first() ?: 'Los datos de la ficha requieren revisión.');
            }
            if ($identity !== '') {
                $claims[$identity][] = count($records);
            }
            $displayName = implode(' ', array_filter([$payload['given_names'] ?? '', $payload['paternal_surname'] ?? '', $payload['maternal_surname'] ?? ''], fn ($part) => is_string($part) && trim($part) !== ''));
            $records[] = ['pre_enrollment_key' => $row->pre_enrollment_key, 'revision_number' => (int) $row->revision_number, 'course_key' => $row->course_key, 'student_name' => $displayName, 'course_name' => $target->name ?? '', 'identity_state' => hash('sha256', json_encode([$personKey, $guardianIdentities], JSON_THROW_ON_ERROR)), 'issues' => $issues];
        }
        foreach ($claims as $indexes) {
            if (count($indexes) > 1) {
                foreach ($indexes as $index) {
                    $records[$index]['issues'][] = 'El documento aparece en más de una ficha confirmada.';
                }
            }
        }
        // If a course is over capacity, leave its whole group for review, rather than choosing students arbitrarily.
        foreach ($courses as $target) {
            if ($target->capacity === null) {
                continue;
            }
            $indexes = array_keys(array_filter($records, fn ($r) => $r['course_key'] === $target->course_key && $r['issues'] === []));
            if (count($indexes) + (int) ($occupied[$target->course_key] ?? 0) > (int) $target->capacity) {
                foreach ($indexes as $index) {
                    $records[$index]['issues'][] = 'El curso no tiene cupos suficientes para todas las fichas aptas.';
                }
            }
        }
        $ready = count(array_filter($records, fn ($r) => $r['issues'] === []));

        return ['academic_year_key' => $year, 'course_key' => $course, 'confirmed' => count($records), 'ready' => $ready, 'requires_review' => count($records) - $ready, 'records' => $records, 'writes_performed' => false];
    }

    /** Bind a confirmation to the exact cohort and scope that was reviewed. */
    public static function fingerprint(array $preview): string
    {
        return hash('sha256', json_encode([$preview['academic_year_key'], $preview['course_key'], $preview['records']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function identity(?string $type, ?string $number): string
    {
        $type = strtolower(trim((string) $type));
        $number = trim((string) $number);
        if ($type === '' || $number === '') {
            return '';
        }
        if ($type === 'rut') {
            $number = ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $number)), '0');
        } else {
            $number = mb_strtoupper($number);
        }

        return $type.'|'.$number;
    }
}
