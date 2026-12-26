<?php

namespace Tests\Unit;

use App\Enrollment\CourseProgression;
use PHPUnit\Framework\TestCase;

final class CourseProgressionTest extends TestCase
{
    public function test_proposes_only_known_transitions(): void
    {
        $progression = new CourseProgression;
        self::assertSame(['level' => 'basica', 'grade' => '3'], $progression->nextLevel('basica', '2'));
        self::assertSame(['level' => 'parvularia', 'grade' => 'nt2'], $progression->nextLevel('parvularia', 'nt1'));
        self::assertSame(['level' => 'basica', 'grade' => '1'], $progression->nextLevel('parvularia', 'nt2'));
        self::assertSame(['level' => 'media', 'grade' => '1'], $progression->nextLevel('basica', '8'));
        self::assertSame(['level' => 'media', 'grade' => '4'], $progression->nextLevel('media', '3'));
        self::assertNull($progression->nextLevel('media', '4'));
        self::assertNull($progression->nextLevel('especial', '2'));
        self::assertNull($progression->nextLevel('basica', ''));
    }

    public function test_returns_all_active_matching_sections_without_selecting_one(): void
    {
        $progression = new CourseProgression;
        $courses = [
            (object) ['course_key' => 'A', 'status' => 'active', 'education_level_code' => 'basica', 'grade_code' => '3', 'section_code' => 'A'],
            (object) ['course_key' => 'B', 'status' => 'active', 'education_level_code' => 'basica', 'grade_code' => '3', 'section_code' => 'B'],
            (object) ['course_key' => 'C', 'status' => 'inactive', 'education_level_code' => 'basica', 'grade_code' => '3', 'section_code' => 'C'],
            (object) ['course_key' => 'D', 'status' => 'active', 'education_level_code' => 'basica', 'grade_code' => '4'],
        ];
        self::assertSame(['A', 'B'], array_column($progression->candidates('basica', '2', $courses), 'course_key'));
        self::assertSame([], $progression->candidates('media', '4', $courses));
    }
}
