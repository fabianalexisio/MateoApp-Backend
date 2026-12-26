<?php

namespace App\Enrollment;

use App\Rules\ChileanRut;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Internal primitive. Call within the formalization transaction and school-wide lock. */
final class PreEnrollmentGuardianTransfer
{
    public function __construct(private readonly PreEnrollmentGuardianResolution $resolver) {}

    public function copy(ConnectionInterface $db, string $pre, int $revision, string $student, string $studentPerson, string $date, array $contacts): void
    {
        $db->transaction(function () use ($db, $pre, $revision, $student, $studentPerson, $date, $contacts): void {
            $used = [];
            $hasPrimary = collect($contacts)->contains(fn ($contact) => is_array($contact) && ($contact['is_primary_contact'] ?? false) === true);
            $hasLinkedAccount = $db->table('gestion_pre_guardian_links as link')
                ->join('gestion_guardian_account_links as account', 'account.guardian_account_link_key', '=', 'link.guardian_account_link_key')
                ->where('link.pre_enrollment_key', $pre)->where('link.revision_number', $revision)
                ->where('link.status', 'active')->whereNull('link.revoked_at')->where('account.status', 'active')->whereNull('account.revoked_at')->exists();
            if ($hasLinkedAccount && ! $hasPrimary) {
                throw ValidationException::withMessages(['guardians' => 'Existe una cuenta vinculada sin contacto principal identificable; requiere revisión.']);
            }
            // When the same person appears more than once, the primary contact's
            // values take precedence; all original entries remain in the revision.
            $contacts = array_merge(
                array_values(array_filter($contacts, fn ($contact) => is_array($contact) && ($contact['is_primary_contact'] ?? false) === true)),
                array_values(array_filter($contacts, fn ($contact) => ! is_array($contact) || ($contact['is_primary_contact'] ?? false) !== true))
            );
            foreach ($contacts as $contact) {
                if (! is_array($contact)) {
                    throw ValidationException::withMessages(['guardians' => 'Los contactos necesitan revisión.']);
                }
                $person = $this->resolver->resolve($db, $pre, $revision, $contact, $studentPerson);
                $name = trim((string) ($contact['given_names'] ?? ''));
                $run = trim((string) ($contact['document_number'] ?? ''));
                $hasData = $name !== '' || $run !== '' || trim((string) ($contact['email'] ?? '')) !== '' || trim((string) ($contact['phone'] ?? '')) !== '' || trim((string) ($contact['relationship_label'] ?? '')) !== '' || ! empty(array_filter(is_array($contact['profile'] ?? null) ? $contact['profile'] : [])) || (bool) ($contact['is_primary_contact'] ?? false) || (bool) ($contact['is_alternate_contact'] ?? false) || (bool) ($contact['is_emergency_contact'] ?? false);
                if (! $hasData && ! $person) {
                    continue;
                }
                if ($run !== '' && Validator::make(['run' => $run], ['run' => ['regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails()) {
                    throw ValidationException::withMessages(['guardians' => 'Un RUN de contacto requiere revisión.']);
                }
                $now = now();
                if (! $person) {
                    $person = (string) Str::ulid();
                    $db->table('gestion_people')->insert(['person_key' => $person, 'given_names' => $name, 'document_type' => $run === '' ? null : 'rut', 'document_number' => $run === '' ? null : $run, 'email' => $contact['email'] ?? null, 'phone' => $contact['phone'] ?? null, 'created_at' => $now, 'updated_at' => $now]);
                }
                $existingPerson = $db->table('gestion_people')->where('person_key', $person)->lockForUpdate()->first();
                if (! $existingPerson) {
                    throw ValidationException::withMessages(['guardians' => 'El apoderado requiere revisión.']);
                }
                $guardian = $db->table('gestion_guardians')->where('person_key', $person)->lockForUpdate()->value('guardian_key');
                if (! $guardian) {
                    $guardian = (string) Str::ulid();
                    $db->table('gestion_guardians')->insert(['guardian_key' => $guardian, 'person_key' => $person, 'created_at' => $now, 'updated_at' => $now]);
                }
                $existing = $db->table('gestion_student_guardians')->where('student_key', $student)->where('guardian_key', $guardian)->whereNull('effective_until')->lockForUpdate()->first();
                $roles = ['is_primary_contact' => (bool) ($contact['is_primary_contact'] ?? false), 'is_alternate_contact' => (bool) ($contact['is_alternate_contact'] ?? false), 'is_emergency_contact' => (bool) ($contact['is_emergency_contact'] ?? false)];
                if ($existing) {
                    $updates = [];
                    foreach ($roles as $role => $enabled) {
                        if ($enabled && ! $existing->$role) {
                            if ($db->table('gestion_student_guardians')->where('student_key', $student)->where($role, true)->whereNull('effective_until')->where('student_guardian_key', '!=', $existing->student_guardian_key)->exists()) {
                                throw ValidationException::withMessages(['guardians' => 'Ya existe otro contacto vigente con esta función; requiere conciliación.']);
                            }
                            $updates[$role] = true;
                        }
                    }
                    if ($updates !== []) {
                        $db->table('gestion_student_guardians')->where('student_guardian_key', $existing->student_guardian_key)->update($updates);
                    }
                    if (isset($used[$person])) {
                        $this->mergeNewContactProfile($db, $existing->student_guardian_key, $contact, $now);
                    }

                    continue;
                }
                foreach ($roles as $role => $enabled) {
                    if ($enabled && $db->table('gestion_student_guardians')->where('student_key', $student)->where($role, true)->whereNull('effective_until')->exists()) {
                        throw ValidationException::withMessages(['guardians' => 'Ya existe un contacto vigente con esta función; requiere conciliación.']);
                    }
                }
                $link = (string) Str::ulid();
                $db->table('gestion_student_guardians')->insert(['student_guardian_key' => $link, 'student_key' => $student, 'guardian_key' => $guardian, 'relationship_label' => $contact['relationship_label'] ?? null, ...$roles, 'effective_from' => $date, 'created_at' => $now]);
                $used[$person] = true;
                $this->mergeNewContactProfile($db, $link, $contact, $now);
            }
        });
    }

    private function mergeNewContactProfile(ConnectionInterface $db, string $link, array $contact, $now): void
    {
        $profile = array_filter(array_intersect_key(is_array($contact['profile'] ?? null) ? $contact['profile'] : [], array_flip(['declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule'])), fn ($value) => $value !== null && $value !== '');
        if ($profile === []) {
            return;
        }
        $existing = $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $link)->first();
        if (! $existing) {
            $db->table('gestion_guardian_contact_profiles')->insert(['student_guardian_key' => $link, ...$profile, 'created_at' => $now, 'updated_at' => $now]);

            return;
        }
        $updates = [];
        foreach ($profile as $field => $value) {
            $current = $existing->$field ?? null;
            if ($current === null || $current === '') {
                $updates[$field] = $value;
            }
        }
        if ($updates !== []) {
            $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $link)->update([...$updates, 'updated_at' => $now]);
        }
    }
}
