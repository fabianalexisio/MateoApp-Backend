<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/** Updates only the school person explicitly linked to the current pre-enrollment. */
final class GuardianSchoolIdentity
{
    public function apply(ConnectionInterface $db, string $key, int $revision, array $changes, ?string $originalRun): void
    {
        $fields = array_intersect_key($changes, array_flip(['given_names', 'document_number', 'email', 'phone']));
        if ($fields === []) {
            return;
        }
        $people = $db->table('gestion_pre_guardian_links as link')
            ->join('gestion_guardian_account_links as account', 'account.guardian_account_link_key', '=', 'link.guardian_account_link_key')
            ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'account.guardian_key')
            ->join('gestion_people as person', 'person.person_key', '=', 'guardian.person_key')
            ->where('link.pre_enrollment_key', $key)->where('link.revision_number', $revision)
            ->where('link.status', 'active')->whereNull('link.revoked_at')->where('account.status', 'active')->whereNull('account.revoked_at')
            ->lockForUpdate()->get(['person.person_key', 'person.document_type', 'person.document_number']);
        if ($people->count() > 1) {
            throw ValidationException::withMessages(['guardian' => 'Hay varios vínculos de apoderado; revísalos antes de guardar.']);
        }
        if ($people->isEmpty()) {
            return;
        }
        $person = $people->first();
        $normalizeRun = static fn ($value) => ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $value)), '0');
        if (! empty($person->document_number) && ! empty($originalRun) && $normalizeRun($person->document_number) !== $normalizeRun($originalRun)) {
            throw ValidationException::withMessages(['guardian' => 'El RUN de la ficha no coincide con el apoderado vinculado; revisa la identidad antes de guardar.']);
        }
        $update = ['updated_at' => now()];
        foreach (['given_names', 'email', 'phone'] as $field) {
            if (array_key_exists($field, $fields)) {
                $update[$field] = $fields[$field];
            }
        }
        if (array_key_exists('given_names', $fields)) {
            $update['paternal_surname'] = null;
            $update['maternal_surname'] = null;
            $update['first_given_name'] = null;
            $update['other_given_names'] = null;
        }
        if (array_key_exists('document_number', $fields)) {
            $run = trim((string) ($fields['document_number'] ?? ''));
            if ($run !== '') {
                $normalize = static fn ($value) => ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $value)), '0');
                $duplicates = $db->table('gestion_people')->where('person_key', '!=', $person->person_key)->where('document_type', 'rut')->lockForUpdate()->get(['document_number']);
                if ($duplicates->contains(fn ($other) => $normalize($other->document_number) === $normalize($run))) {
                    throw ValidationException::withMessages(['guardian' => 'Este RUN ya corresponde a otra persona del colegio. Revisa el vínculo antes de guardar.']);
                }
                $update['document_type'] = 'rut';
                $update['document_number'] = $run;
            } elseif ($person->document_number !== null && trim((string) $person->document_number) !== '') {
                throw ValidationException::withMessages(['guardian' => 'No se puede eliminar el RUN de una cuenta vinculada.']);
            }
        }
        $db->table('gestion_people')->where('person_key', $person->person_key)->update($update);
    }

    /** Return names only for accounts with one unambiguous active school link. */
    public function namesForAccounts(ConnectionInterface $db, array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }
        $rows = $db->table('gestion_guardian_account_links as account')
            ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'account.guardian_key')
            ->join('gestion_people as person', 'person.person_key', '=', 'guardian.person_key')
            ->whereIn('account.platform_user_uuid', $uuids)->where('account.status', 'active')->whereNull('account.revoked_at')
            ->get(['account.platform_user_uuid', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname'])
            ->groupBy('platform_user_uuid');
        $names = [];
        foreach ($rows as $uuid => $persons) {
            if ($persons->count() !== 1) {
                continue;
            }
            $person = $persons->first();
            $name = trim(implode(' ', array_filter([$person->given_names, $person->paternal_surname, $person->maternal_surname], fn ($part) => is_string($part) && trim($part) !== '')));
            if ($name !== '') {
                $names[$uuid] = $name;
            }
        }

        return $names;
    }
}
