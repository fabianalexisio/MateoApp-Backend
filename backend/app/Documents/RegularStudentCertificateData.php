<?php

namespace App\Documents;

use App\Enrollment\PreEnrollmentCipher;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

final class RegularStudentCertificateData
{
    public function __construct(private readonly RegularStudentCertificateText $text) {}

    /** @return array{name: string, document: string, document_type: string, text: string, issued_on: DateTimeImmutable} */
    public function prepare(ConnectionInterface $db, string $schoolUuid, string $kind, string $key, string $today): array
    {
        $date = new DateTimeImmutable($today);
        $year = (int) $date->format('Y');
        $pre = null;
        $studentKey = null;
        if ($kind === 'student') {
            $personFields = ['student.student_key', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_number'];
            if ($db->getSchemaBuilder()->hasColumn('gestion_people', 'document_type')) {
                $personFields[] = 'person.document_type';
            }
            $person = $db->table('gestion_students as student')->join('gestion_people as person', 'person.person_key', '=', 'student.person_key')
                ->where('student.student_key', $key)->first($personFields);
            if (! $person) {
                abort(404);
            }
            $studentKey = $person->student_key;
            $identity = (array) $person;
        } elseif ($kind === 'pre') {
            $pre = $this->confirmedPreEnrollment($db, $year, $key, null);
            if (! $pre) {
                throw ValidationException::withMessages(['certificate' => 'La última ficha de prematrícula no está confirmada o no corresponde al año actual o siguiente.']);
            }
            $identity = (new PreEnrollmentCipher(config('pre-enrollment.keys', [])))->decrypt(
                $pre->payload_ciphertext, $pre->payload_sha256, $schoolUuid, $pre->pre_enrollment_key, (int) $pre->revision_number, $pre->encryption_key_version,
            );
            $studentKey = $pre->student_key;
        } else {
            abort(404);
        }
        $current = $studentKey ? $db->table('gestion_enrollments as e')
            ->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'e.academic_year_key')
            ->join('gestion_courses as c', function ($join): void {
                $join->on('c.course_key', '=', 'e.course_key')->on('c.academic_year_key', '=', 'e.academic_year_key');
            })->where('e.student_key', $studentKey)->where('y.year_number', $year)
            ->whereIn('e.status', ['active', 'enrolled'])->whereNotNull('e.enrolled_on')->where('e.enrolled_on', '<=', $today)
            ->first(['e.enrollment_key', 'c.name as course_name', 'y.year_number']) : null;
        $nextEnrollment = $studentKey ? $db->table('gestion_enrollments as e')
            ->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'e.academic_year_key')
            ->join('gestion_courses as c', function ($join): void {
                $join->on('c.course_key', '=', 'e.course_key')->on('c.academic_year_key', '=', 'e.academic_year_key');
            })->where('e.student_key', $studentKey)->where('y.year_number', $year + 1)
            ->whereIn('e.status', ['active', 'enrolled'])->whereNotNull('e.enrolled_on')->where('e.enrolled_on', '<=', $today)
            ->first(['e.enrollment_key', 'c.name as course_name', 'y.year_number']) : null;
        if ($pre === null && $studentKey && ! $nextEnrollment) {
            $pre = $this->confirmedPreEnrollment($db, $year, null, $studentKey, $current !== null);
        }
        $name = trim(implode(' ', array_filter([$identity['given_names'] ?? '', $identity['paternal_surname'] ?? '', $identity['maternal_surname'] ?? ''])));
        $document = trim((string) ($identity['document_number'] ?? ''));
        if ($name === '' || $document === '') {
            throw ValidationException::withMessages(['certificate' => 'El estudiante necesita nombre y documento de identidad.']);
        }
        $profile = is_array($identity['profile'] ?? null) ? $identity['profile'] : [];
        $declaredSex = $profile['declared_sex'] ?? null;
        $profileEnrollment = $current ?? $nextEnrollment;
        if ($profileEnrollment && $db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
            $declaredSex = $db->table('gestion_enrollment_profiles')->where('enrollment_key', $profileEnrollment->enrollment_key)->value('declared_sex') ?? $declaredSex;
        }
        try {
            $text = $this->text->compose($date,
                $current ? ['year' => (int) $current->year_number, 'course' => $current->course_name] : null,
                $nextEnrollment ? ['year' => (int) $nextEnrollment->year_number, 'course' => $nextEnrollment->course_name] : ($pre ? ['year' => (int) $pre->year_number, 'course' => $pre->course_name] : null),
                is_string($declaredSex) ? $declaredSex : null,
            );
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['certificate' => 'No hay matrícula vigente ni prematrícula confirmada para emitir el certificado.']);
        }

        return ['name' => $name, 'document' => $document, 'document_type' => $identity['document_type'] ?? '', 'text' => $text, 'issued_on' => $date];
    }

    private function confirmedPreEnrollment(ConnectionInterface $db, int $year, ?string $key, ?string $student, bool $nextYearOnly = false): ?object
    {
        return $db->table('gestion_pre_enrollments as p')
            ->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'p.academic_year_key')
            ->join('gestion_courses as c', function ($join): void {
                $join->on('c.course_key', '=', 'p.course_key')->on('c.academic_year_key', '=', 'p.academic_year_key');
            })
            ->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
            ->join('gestion_pre_enrollment_confirmations as confirmation', function ($join): void {
                $join->on('confirmation.pre_enrollment_key', '=', 'r.pre_enrollment_key')->on('confirmation.revision_number', '=', 'r.revision_number');
            })
            ->whereIn('p.status', ['pending', 'in_review', 'formalized'])->whereIn('y.year_number', $nextYearOnly ? [$year + 1] : [$year, $year + 1])
            ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
            ->when($key, fn ($q) => $q->where('p.pre_enrollment_key', $key))
            ->when($student, fn ($q) => $q->where('p.student_key', $student))
            ->orderBy('y.year_number')
            ->first(['p.pre_enrollment_key', 'p.student_key', 'y.year_number', 'c.name as course_name', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
    }
}
