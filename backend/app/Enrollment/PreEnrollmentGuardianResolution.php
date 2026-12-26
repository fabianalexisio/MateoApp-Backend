<?php

namespace App\Enrollment;

use App\Rules\ChileanRut;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Resolve a guardian using a verified link or an unambiguous valid RUN. */
final class PreEnrollmentGuardianResolution
{
    public function resolve(ConnectionInterface $db, string $pre, int $revision, array $contact, string $studentPerson): ?string
    {
        $primary = ($contact['is_primary_contact'] ?? false) === true;
        $links = $primary ? $db->table('gestion_pre_guardian_links as link')
            ->join('gestion_guardian_account_links as account', 'account.guardian_account_link_key', '=', 'link.guardian_account_link_key')
            ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'account.guardian_key')
            ->join('gestion_people as person', 'person.person_key', '=', 'guardian.person_key')
            ->where('link.pre_enrollment_key', $pre)->where('link.revision_number', $revision)
            ->where('link.status', 'active')->whereNull('link.revoked_at')
            ->where('account.status', 'active')->whereNull('account.revoked_at')
            ->get(['person.person_key', 'person.document_type', 'person.document_number']) : collect();
        if ($links->count() > 1) {
            throw ValidationException::withMessages(['guardian' => 'La ficha tiene varios vínculos activos; revisa el apoderado.']);
        }
        $linked = $links->first();
        $selected = $contact['existing_person_key'] ?? null;
        if ($linked && $selected && $linked->person_key !== $selected) {
            throw ValidationException::withMessages(['guardian' => 'El vínculo del apoderado no coincide con la ficha revisada.']);
        }
        $run = trim((string) ($contact['document_number'] ?? ''));
        $validRun = $run !== '' && ! Validator::make(['run' => $run], ['run' => ['regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails();
        if ($selected && ! $linked && (! $validRun || ! preg_match('/\A[0-9a-f]{64}\z/', (string) ($contact['existing_person_review'] ?? '')))) {
            throw ValidationException::withMessages(['guardian' => 'La identidad seleccionada del apoderado requiere revisión.']);
        }
        $chosen = $linked->person_key ?? $selected;
        $normalize = static fn ($value): string => ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', (string) $value)), '0');
        $matches = $validRun ? $db->table('gestion_people')->where('document_type', 'rut')->get(['person_key', 'document_number'])
            ->filter(fn ($person) => $normalize($person->document_number) === $normalize($run))->values() : collect();
        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['guardian' => 'Existen varias personas con el RUN del apoderado.']);
        }
        if ($chosen) {
            $person = $db->table('gestion_people')->where('person_key', $chosen)->first(['person_key', 'document_number']);
            if (! $person || $chosen === $studentPerson) {
                throw ValidationException::withMessages(['guardian' => 'El apoderado vinculado requiere revisión.']);
            }
            if ($validRun && ($matches->count() !== 1 || $matches->first()->person_key !== $chosen)) {
                throw ValidationException::withMessages(['guardian' => 'El RUN del apoderado no coincide con la persona vinculada.']);
            }

            return $chosen;
        }
        if ($matches->isNotEmpty()) {
            $person = $matches->first()->person_key;
            if ($person === $studentPerson) {
                throw ValidationException::withMessages(['guardian' => 'El apoderado no puede ser el mismo estudiante.']);
            }

            return $person;
        }

        return null;
    }
}
