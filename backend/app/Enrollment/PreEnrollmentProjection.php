<?php

namespace App\Enrollment;

use Illuminate\Validation\ValidationException;

/** Prepare declared values without inventing missing data or altering the source revision. */
final class PreEnrollmentProjection
{
    public function prepare(array $snapshot, array $courseNames): array
    {
        $names = trim((string) ($snapshot['given_names'] ?? ''));
        if ($names === '') {
            throw ValidationException::withMessages(['given_names' => 'La ficha necesita un nombre para crear al estudiante.']);
        }
        $person = array_intersect_key($snapshot, array_flip(['given_names', 'first_given_name', 'other_given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number', 'birth_date', 'email', 'phone']));
        $person['given_names'] = $names;
        $profile = is_array($snapshot['profile'] ?? null) ? $snapshot['profile'] : [];
        $enrollmentProfile = array_intersect_key($profile, array_flip(['declared_sex', 'declared_nationality', 'declared_commune', 'previous_school', 'lives_with', 'sibling_count', 'siblings_courses']));
        $enrollmentProfile['is_new_student'] = false;
        $keys = $profile['siblings_course_keys'] ?? null;
        if (is_array($keys) && $keys !== []) {
            $names = [];
            foreach ($keys as $key) {
                if (! is_string($key) || ! array_key_exists($key, $courseNames)) {
                    throw ValidationException::withMessages(['siblings_courses' => 'Uno de los cursos declarados de hermanos requiere revisión.']);
                }
                $names[] = $courseNames[$key];
            }
            $label = implode(', ', $names);
            if (mb_strlen($label) > 160) {
                throw ValidationException::withMessages(['siblings_courses' => 'Los cursos declarados de hermanos superan el espacio disponible en matrícula.']);
            }
            $enrollmentProfile['siblings_courses'] = $label;
        }
        $address = array_intersect_key($snapshot, array_flip(['address_line', 'commune_code', 'region_code', 'country_code']));
        $guardians = $snapshot['guardians'] ?? [];
        if (! is_array($guardians) || ! array_is_list($guardians) || count($guardians) > 3) {
            throw ValidationException::withMessages(['guardians' => 'Los contactos de la ficha requieren revisión.']);
        }
        foreach ($guardians as $guardian) {
            if (! is_array($guardian)) {
                throw ValidationException::withMessages(['guardians' => 'Los contactos de la ficha requieren revisión.']);
            }
        }

        return ['person' => $person, 'address' => $address, 'profile' => $enrollmentProfile, 'guardians' => $guardians];
    }
}
