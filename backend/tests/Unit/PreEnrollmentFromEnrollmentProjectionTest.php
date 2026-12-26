<?php

namespace Tests\Unit;

use App\Enrollment\PreEnrollmentFromEnrollmentProjection;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PreEnrollmentFromEnrollmentProjectionTest extends TestCase
{
    public function test_reuses_existing_information_without_generating_people_or_accounts(): void
    {
        $record = (new PreEnrollmentFromEnrollmentProjection)->prepare(
            ['given_names' => 'Ana', 'document_number' => '123', 'person_key' => 'existing'],
            ['address_line' => 'Calle 1'],
            ['lives_with' => 'Familia', 'is_new_student' => true],
            [['given_names' => 'Apoderado', 'is_primary_contact' => 1, 'guardian_key' => 'existing', 'profile' => ['occupation' => 'Oficio']]]
        );
        self::assertSame('Ana', $record['given_names']);
        self::assertSame('Calle 1', $record['address_line']);
        self::assertFalse($record['profile']['is_new_student']);
        self::assertTrue($record['guardians'][0]['is_primary_contact']);
        self::assertSame('Oficio', $record['guardians'][0]['profile']['occupation']);
        self::assertArrayNotHasKey('person_key', $record);
        self::assertArrayNotHasKey('guardian_key', $record['guardians'][0]);
        self::assertArrayNotHasKey('enrolled_on', $record);
    }

    public function test_requires_review_if_contacts_exceed_supported_slots(): void
    {
        $this->expectException(ValidationException::class);
        (new PreEnrollmentFromEnrollmentProjection)->prepare([], null, null, [[], [], [], []]);
    }
}
