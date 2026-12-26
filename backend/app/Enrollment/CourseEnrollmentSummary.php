<?php

namespace App\Enrollment;

use DateTimeImmutable;

final class CourseEnrollmentSummary
{
    /** @return array{active_students: int, withdrawn_students: int, male_students: int, female_students: int, other_students: int, average_age: ?float, age_count: int} */
    public function summarize(iterable $records, string $today): array
    {
        $students = [];
        foreach ($records as $record) {
            $key = (string) $record->student_key;
            $status = (string) $record->status;
            if (in_array($status, ['active', 'enrolled'], true)) {
                if (! isset($students[$key]) || ! $students[$key]['active']) {
                    $students[$key] = ['active' => true, 'withdrawn' => false, 'sex' => strtoupper(trim((string) ($record->declared_sex ?? ''))), 'birth_date' => $record->birth_date ?? null];
                }
            } elseif ($status === 'withdrawn' && ! isset($students[$key])) {
                $students[$key] = ['active' => false, 'withdrawn' => true, 'sex' => '', 'birth_date' => null];
            }
        }

        $date = new DateTimeImmutable($today);
        $active = $withdrawn = $male = $female = $other = 0;
        $ages = [];
        foreach ($students as $student) {
            if (! $student['active']) {
                $withdrawn += (int) $student['withdrawn'];

                continue;
            }
            $active++;
            match ($student['sex']) {
                'M' => $male++,
                'F' => $female++,
                default => $other++,
            };
            $rawDate = (string) ($student['birth_date'] ?? '');
            $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate);
            if ($birthDate && $birthDate->format('Y-m-d') === $rawDate && $birthDate <= $date) {
                $age = $birthDate->diff($date)->y;
                if ($age <= 125) {
                    $ages[] = $age;
                }
            }
        }

        return [
            'active_students' => $active,
            'withdrawn_students' => $withdrawn,
            'male_students' => $male,
            'female_students' => $female,
            'other_students' => $other,
            'average_age' => $ages === [] ? null : round(array_sum($ages) / count($ages), 1),
            'age_count' => count($ages),
        ];
    }
}
