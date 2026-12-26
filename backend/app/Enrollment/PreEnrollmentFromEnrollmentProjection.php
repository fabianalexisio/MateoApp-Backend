<?php

namespace App\Enrollment;

use Illuminate\Validation\ValidationException;

/** Build an annual review from the student's existing enrollment data. */
final class PreEnrollmentFromEnrollmentProjection
{
    public function prepare(array $person, ?array $address, ?array $profile, array $contacts): array
    {
        if (! array_is_list($contacts) || count($contacts) > 3) {
            throw ValidationException::withMessages(['guardians' => 'Los contactos de la matrícula requieren revisión.']);
        }
        $record = array_intersect_key($person, array_flip(['given_names', 'first_given_name', 'other_given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number', 'birth_date', 'email', 'phone']));
        $record += array_intersect_key($address ?? [], array_flip(['address_line', 'commune_code', 'region_code', 'country_code']));
        $record['profile'] = array_intersect_key($profile ?? [], array_flip(['declared_sex', 'declared_nationality', 'declared_commune', 'previous_school', 'lives_with', 'sibling_count', 'siblings_courses']));
        $record['profile']['is_new_student'] = false;
        $record['guardians'] = [];
        foreach ($contacts as $contact) {
            if (! is_array($contact)) {
                throw ValidationException::withMessages(['guardians' => 'Los contactos de la matrícula requieren revisión.']);
            }
            $guardian = array_intersect_key($contact, array_flip(['given_names', 'document_number', 'email', 'phone', 'relationship_label', 'is_primary_contact', 'is_alternate_contact', 'is_emergency_contact']));
            foreach (['is_primary_contact', 'is_alternate_contact', 'is_emergency_contact'] as $role) {
                $guardian[$role] = (bool) ($guardian[$role] ?? false);
            }
            $guardian['profile'] = array_intersect_key(is_array($contact['profile'] ?? null) ? $contact['profile'] : [], array_flip(['declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule']));
            $record['guardians'][] = $guardian;
        }

        return $record;
    }
}
