<?php

namespace App\Enrollment;

/** Proposes a next level; enrollment decisions remain with the school. */
final class CourseProgression
{
    /** @return array{level: string, grade: string}|null */
    public function nextLevel(string $level, string $grade): ?array
    {
        $level = strtolower(trim($level));
        $grade = strtolower(trim($grade));

        if ($level === 'parvularia' && $grade === 'nt1') {
            return ['level' => 'parvularia', 'grade' => 'nt2'];
        }
        if ($level === 'parvularia' && $grade === 'nt2') {
            return ['level' => 'basica', 'grade' => '1'];
        }
        if ($level === 'basica' && preg_match('/^[1-7]$/', $grade)) {
            return ['level' => 'basica', 'grade' => (string) ((int) $grade + 1)];
        }
        if ($level === 'basica' && $grade === '8') {
            return ['level' => 'media', 'grade' => '1'];
        }
        if ($level === 'media' && preg_match('/^[1-3]$/', $grade)) {
            return ['level' => 'media', 'grade' => (string) ((int) $grade + 1)];
        }

        // Graduation, missing grades, special/adult education and other paths
        // cannot be inferred from a general promotion rule.
        return null;
    }

    /**
     * @param  iterable<object>  $courses  Candidate courses already scoped to the destination year.
     * @return list<object> Eligible active courses; the caller must confirm a choice.
     */
    public function candidates(string $level, string $grade, iterable $courses): array
    {
        $next = $this->nextLevel($level, $grade);
        if ($next === null) {
            return [];
        }

        $matches = [];
        foreach ($courses as $course) {
            if (($course->status ?? null) === 'active'
                && strtolower(trim((string) ($course->education_level_code ?? ''))) === $next['level']
                && strtolower(trim((string) ($course->grade_code ?? ''))) === $next['grade']) {
                $matches[] = $course;
            }
        }

        return $matches;
    }
}
