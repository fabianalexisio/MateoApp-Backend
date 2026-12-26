<?php

namespace Tests\Unit;

use App\Enrollment\PreEnrollmentProjection;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PreEnrollmentProjectionTest extends TestCase
{
    public function test_keeps_partial_guardians_and_declared_values_without_inventing_data(): void
    {
        $snapshot = ['given_names' => '  Ana  ', 'profile' => ['is_new_student' => true, 'sibling_count' => 1, 'siblings_course_keys' => ['c']], 'guardians' => [['given_names' => '', 'document_number' => null, 'is_primary_contact' => true]], 'address_line' => 'Calle'];
        $result = (new PreEnrollmentProjection)->prepare($snapshot, ['c' => '3° Básico']);
        self::assertSame('Ana', $result['person']['given_names']);
        self::assertFalse($result['profile']['is_new_student']);
        self::assertSame('3° Básico', $result['profile']['siblings_courses']);
        self::assertSame($snapshot['guardians'], $result['guardians']);
        self::assertSame('Calle', $result['address']['address_line']);
        self::assertArrayNotHasKey('document_number', $result['person']);
    }

    public function test_rejects_unmapped_course_instead_of_silently_losing_it(): void
    {
        $this->expectException(ValidationException::class);
        (new PreEnrollmentProjection)->prepare(['given_names' => 'Estudiante', 'profile' => ['siblings_course_keys' => ['missing']]], []);
    }
}
