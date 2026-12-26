<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/** Read-only planning: candidates are never promoted or enrolled by this class. */
final class PreEnrollmentNextYearPreview
{
    public function assess(ConnectionInterface $db, string $sourceYear, string $destinationYear, ?string $sourceCourse = null): array
    {
        $years = $db->table('gestion_academic_years')->whereIn('academic_year_key', [$sourceYear, $destinationYear])->get()->keyBy('academic_year_key');
        $source = $years->get($sourceYear);
        $destination = $years->get($destinationYear);
        if (! $source || ! $destination || $source->establishment_key !== $destination->establishment_key
            || (int) $destination->year_number !== (int) $source->year_number + 1 || ! in_array($destination->status, ['preparation', 'active'], true)) {
            throw ValidationException::withMessages(['academic_year' => 'Selecciona años consecutivos del mismo establecimiento y un destino abierto o en preparación.']);
        }
        if ($sourceCourse !== null && ! $db->table('gestion_courses')->where('academic_year_key', $sourceYear)->where('course_key', $sourceCourse)->exists()) {
            throw ValidationException::withMessages(['source_course_key' => 'Selecciona un curso del año de origen.']);
        }
        $courses = $db->table('gestion_courses')->where('academic_year_key', $destinationYear)->where('status', 'active')->get(['course_key', 'name', 'status', 'education_level_code', 'grade_code']);
        $rows = $db->table('gestion_enrollments as e')
            ->join('gestion_students as s', 's.student_key', '=', 'e.student_key')
            ->join('gestion_people as p', 'p.person_key', '=', 's.person_key')
            ->join('gestion_courses as c', function ($join): void {
                $join->on('c.course_key', '=', 'e.course_key')->on('c.academic_year_key', '=', 'e.academic_year_key');
            })
            ->where('e.academic_year_key', $sourceYear)->whereIn('e.status', ['active', 'enrolled'])->where('s.status', 'active')
            ->when($sourceCourse !== null, fn ($query) => $query->where('e.course_key', $sourceCourse))
            ->orderBy('p.paternal_surname')->orderBy('p.maternal_surname')->orderBy('p.given_names')->limit(5001)
            ->get(['e.student_key', 'e.course_key', 'c.name as source_course_name', 'c.education_level_code', 'c.grade_code', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname']);
        if ($rows->count() > 5000) {
            throw ValidationException::withMessages(['records' => 'Hay demasiados estudiantes para revisar a la vez; selecciona un curso.']);
        }
        $studentKeys = $rows->pluck('student_key')->all();
        $existing = $db->table('gestion_pre_enrollments')->where('academic_year_key', $destinationYear)->whereIn('student_key', $studentKeys)->pluck('student_key')->all();
        // Una matrícula retirada también requiere revisión o reincorporación,
        // nunca una ficha nueva que oculte ese historial.
        $enrolled = $db->table('gestion_enrollments')->where('academic_year_key', $destinationYear)->whereIn('student_key', $studentKeys)->pluck('student_key')->all();
        $duplicateSource = array_count_values($studentKeys);
        $progression = new CourseProgression;
        $records = $rows->map(function ($row) use ($courses, $existing, $enrolled, $duplicateSource, $progression): array {
            $candidates = $progression->candidates((string) $row->education_level_code, (string) $row->grade_code, $courses);

            return ['student_key' => $row->student_key, 'source_course_key' => $row->course_key, 'source_course_name' => $row->source_course_name,
                'name' => trim(implode(' ', array_filter([$row->given_names, $row->paternal_surname, $row->maternal_surname]))),
                'suggested_courses' => array_map(fn ($course) => ['course_key' => $course->course_key, 'name' => $course->name], $candidates),
                'already_in_pre_enrollment' => in_array($row->student_key, $existing, true), 'already_enrolled' => in_array($row->student_key, $enrolled, true),
                'duplicate_source_enrollment' => ($duplicateSource[$row->student_key] ?? 0) > 1,
                'requires_course_decision' => true];
        })->all();

        // Unlinked destination snapshots must be checked by identity before any
        // future creation step; student_key alone cannot prove uniqueness.
        $unlinked = $db->table('gestion_pre_enrollments')->where('academic_year_key', $destinationYear)->whereNull('student_key')->count();

        $closed = $db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures')
            && $db->table('gestion_pre_enrollment_annual_closures')->where('destination_year_key', $destinationYear)->where('status', 'closed')->exists();

        return ['source_year' => (int) $source->year_number, 'destination_year' => (int) $destination->year_number, 'records' => $records,
            'unlinked_destination_records' => $unlinked, 'destination_closed' => $closed, 'writes_performed' => false];
    }
}
