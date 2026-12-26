<?php

namespace Tests\Unit;

use App\Enrollment\CourseEnrollmentSummary;
use PHPUnit\Framework\TestCase;

class CourseEnrollmentSummaryTest extends TestCase
{
    public function test_counts_unique_active_students_and_excludes_invalid_birth_dates(): void
    {
        $rows = [
            (object) ['student_key' => 'a', 'status' => 'withdrawn'],
            (object) ['student_key' => 'a', 'status' => 'active', 'declared_sex' => 'M', 'birth_date' => '2016-07-01'],
            (object) ['student_key' => 'a', 'status' => 'active', 'declared_sex' => 'M', 'birth_date' => '2016-07-01'],
            (object) ['student_key' => 'b', 'status' => 'enrolled', 'declared_sex' => 'F', 'birth_date' => '2015-01-01'],
            (object) ['student_key' => 'c', 'status' => 'active', 'declared_sex' => null, 'birth_date' => '2027-01-01'],
            (object) ['student_key' => 'd', 'status' => 'withdrawn', 'declared_sex' => 'M', 'birth_date' => '2010-01-01'],
        ];

        self::assertSame([
            'active_students' => 3,
            'withdrawn_students' => 1,
            'male_students' => 1,
            'female_students' => 1,
            'other_students' => 1,
            'average_age' => 10.5,
            'age_count' => 2,
        ], (new CourseEnrollmentSummary)->summarize($rows, '2026-12-21'));
    }

    public function test_all_students_are_counted_when_a_course_has_more_than_one_page(): void
    {
        $rows = array_map(fn (int $i) => (object) [
            'student_key' => "student-$i", 'status' => 'active', 'declared_sex' => 'F', 'birth_date' => '2016-01-01',
        ], range(1, 32));

        $summary = (new CourseEnrollmentSummary)->summarize($rows, '2026-12-21');
        self::assertSame(32, $summary['active_students']);
        self::assertSame(32, $summary['female_students']);
        self::assertSame(32, $summary['age_count']);
        self::assertSame(10.0, $summary['average_age']);
    }

    public function test_empty_and_missing_dates_return_no_average(): void
    {
        $rows = [(object) ['student_key' => 'a', 'status' => 'active', 'birth_date' => '2020-02-31']];
        $summary = (new CourseEnrollmentSummary)->summarize($rows, '2026-12-21');
        self::assertNull($summary['average_age']);
        self::assertSame(0, $summary['age_count']);
        self::assertSame(1, $summary['other_students']);
    }
}
