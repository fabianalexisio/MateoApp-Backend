<?php

namespace App\Enrollment;

use App\Rules\ChileanRut;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Prepara fichas con cursos confirmados, dentro de la Gestión autorizada. */
final class PreEnrollmentNextYearCreate
{
    public function __construct(private readonly PreEnrollmentCipher $cipher, private readonly HealthRecordCipher $healthCipher) {}

    public function create(ConnectionInterface $db, int $schoolId, string $school, string $sourceYear, string $destinationYear, array $selections, string $actor, string $today, ?string $ip, bool $allowHealth, bool $allowDeclarations): array
    {
        return $db->transaction(function () use ($db, $schoolId, $school, $sourceYear, $destinationYear, $selections, $actor, $today, $ip, $allowHealth, $allowDeclarations): array {
            if (! $db->table('gestion_installations')->where('installation_id', 1)->where('school_uuid', $school)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['school' => 'La instalación no corresponde al colegio.']);
            }
            $db->table('gestion_academic_years')->whereIn('academic_year_key', [$sourceYear, $destinationYear])->orderBy('academic_year_key')->lockForUpdate()->get();
            PreEnrollmentAnnualReconciliation::assertOpen($db, $destinationYear);
            $sourceCourses = array_values(array_unique(array_column($selections, 'source_course_key')));
            if (count($sourceCourses) !== 1) {
                throw ValidationException::withMessages(['students' => 'Prepara un curso de origen a la vez.']);
            }
            $preview = (new PreEnrollmentNextYearPreview)->assess($db, $sourceYear, $destinationYear, $sourceCourses[0]);
            if ($preview['unlinked_destination_records'] > 0) {
                throw ValidationException::withMessages(['records' => 'Hay fichas del año de destino sin estudiante vinculado; concílialas antes de preparar el proceso.']);
            }
            $available = collect($preview['records'])->keyBy('student_key');
            $keys = array_column($selections, 'student_key');
            if (count($keys) !== count(array_unique($keys))) {
                throw ValidationException::withMessages(['students' => 'La selección contiene estudiantes duplicados.']);
            }
            $destinations = $db->table('gestion_courses')->where('academic_year_key', $destinationYear)->where('status', 'active')
                ->whereIn('course_key', array_column($selections, 'course_key'))->lockForUpdate()->get(['course_key'])->pluck('course_key')->all();
            $db->table('gestion_students')->whereIn('student_key', $keys)->orderBy('student_key')->lockForUpdate()->get();
            $enrollments = $db->table('gestion_enrollments')->where('academic_year_key', $sourceYear)->whereIn('student_key', $keys)
                ->whereIn('status', ['active', 'enrolled'])->orderBy('student_key')->lockForUpdate()->get()->groupBy('student_key');
            $version = (string) config('pre-enrollment.key_version', '');
            $healthVersion = (string) config('enrollment-health.key_version', '');
            $normalize = static fn ($value): string => ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', (string) $value)), '0');
            $identities = null;
            $created = 0;
            foreach ($selections as $selection) {
                $student = $selection['student_key'];
                $item = $available->get($student);
                $source = $enrollments->get($student, collect());
                if (! $item || $item['source_course_key'] !== $selection['source_course_key'] || $item['already_in_pre_enrollment'] || $item['already_enrolled'] || $item['duplicate_source_enrollment'] || $source->count() !== 1
                    || ! in_array($selection['course_key'], $destinations, true)
                    || $db->table('gestion_enrollments')->where('academic_year_key', $destinationYear)->where('student_key', $student)->exists()) {
                    throw ValidationException::withMessages(['students' => 'La selección cambió o requiere revisión; vuelve a preparar la lista.']);
                }
                $source = $source->first();
                $person = $db->table('gestion_students as s')->join('gestion_people as p', 'p.person_key', '=', 's.person_key')
                    ->where('s.student_key', $student)->first(['p.*']);
                if (! $person) {
                    throw ValidationException::withMessages(['students' => 'No se encuentra el estudiante de la matrícula.']);
                }
                $address = $db->table('gestion_person_addresses')->where('person_key', $person->person_key)->where('is_primary', true)->orderByDesc('created_at')->first();
                $profile = $db->table('gestion_enrollment_profiles')->where('enrollment_key', $source->enrollment_key)->first();
                $guardians = $db->table('gestion_student_guardians as sg')->join('gestion_guardians as g', 'g.guardian_key', '=', 'sg.guardian_key')
                    ->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')
                    ->leftJoin('gestion_guardian_contact_profiles as profile', 'profile.student_guardian_key', '=', 'sg.student_guardian_key')
                    ->where('sg.student_key', $student)->where('sg.effective_from', '<=', $today)
                    ->where(fn ($q) => $q->whereNull('sg.effective_until')->orWhere('sg.effective_until', '>=', $today))
                    ->lockForUpdate()->get(['sg.*', 'g.guardian_key', 'p.person_key', 'p.document_type', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname', 'p.document_number', 'p.email', 'p.phone', 'profile.declared_nationality', 'profile.address_line', 'profile.education_level', 'profile.occupation', 'profile.work_schedule']);
                if ($guardians->count() > 3 || $guardians->where('is_primary_contact', 1)->count() > 1) {
                    throw ValidationException::withMessages(['guardians' => 'Los contactos principales requieren conciliación.']);
                }
                $primary = $guardians->first(fn ($g) => (bool) $g->is_primary_contact);
                $account = $primary ? (new EnrollmentGuardianAccounts)->verifiedAccount($db, $primary->guardian_key, true) : null;
                foreach ($guardians as $guardian) {
                    if ($guardian->person_key === $person->person_key) {
                        throw ValidationException::withMessages(['guardians' => 'El estudiante no puede ser su propio apoderado; revisa la matrícula.']);
                    }
                    $run = trim((string) ($guardian->document_number ?? ''));
                    $validRun = $guardian->document_type === 'rut' && ! Validator::make(['run' => $run], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails();
                    if (! $validRun && (! $primary || $primary->guardian_key !== $guardian->guardian_key || ! $account)) {
                        throw ValidationException::withMessages(['guardians' => 'Un contacto sin identidad verificada requiere conciliación antes de continuar.']);
                    }
                    if ($validRun) {
                        $identities ??= $db->table('gestion_people')->where('document_type', 'rut')->get(['person_key', 'document_number'])->groupBy(fn ($candidate) => $normalize($candidate->document_number));
                        $matches = $identities->get($normalize($run), collect());
                        if ($matches->count() !== 1 || $matches->first()->person_key !== $guardian->person_key) {
                            throw ValidationException::withMessages(['guardians' => 'La identidad de un contacto requiere conciliación antes de continuar.']);
                        }
                    }
                }
                $contacts = $guardians->map(fn ($g) => ['given_names' => trim(implode(' ', array_filter([$g->given_names, $g->paternal_surname, $g->maternal_surname]))),
                    'document_number' => $g->document_number, 'email' => $g->email, 'phone' => $g->phone, 'relationship_label' => $g->relationship_label,
                    'is_primary_contact' => (bool) $g->is_primary_contact, 'is_alternate_contact' => (bool) $g->is_alternate_contact, 'is_emergency_contact' => (bool) $g->is_emergency_contact,
                    'profile' => ['declared_nationality' => $g->declared_nationality, 'address_line' => $g->address_line, 'education_level' => $g->education_level, 'occupation' => $g->occupation, 'work_schedule' => $g->work_schedule]])->all();
                $payload = (new PreEnrollmentFromEnrollmentProjection)->prepare((array) $person, $address ? (array) $address : null, $profile ? (array) $profile : null, $contacts);
                $pre = (string) Str::ulid();
                foreach (['health' => 'enrollment_health', 'declarations' => 'declaration_'.$source->enrollment_key] as $section => $type) {
                    $exists = $db->table('gestion_student_health_records')->where('student_key', $student)->where('health_record_type_code', $type)
                        ->where('effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $today))->exists();
                    if (! $exists) continue;
                    if (($section === 'health' && ! $allowHealth) || ($section === 'declarations' && ! $allowDeclarations)) {
                        throw ValidationException::withMessages(['sensitive' => 'La copia requiere habilitar y autorizar las secciones sensibles correspondientes.']);
                    }
                    $sensitive = (new HealthRecordStore($this->healthCipher, $type))->read($db, $school, $student, $actor, $today);
                    if ($sensitive === null) throw ValidationException::withMessages(['sensitive' => 'El antecedente sensible cambió; vuelve a revisar.']);
                    unset($sensitive['reviewed_academic_year_key']);
                    $sealed = $this->healthCipher->encrypt($sensitive, $school, $pre, $pre, $healthVersion, 'pre_enrollment_'.$section);
                    $payload['_sensitive_'.$section] = ['ciphertext' => base64_encode($sealed['ciphertext']), 'sha256' => $sealed['sha256'], 'key_version' => $sealed['key_version']];
                    $db->table('gestion_sensitive_access_events')->insert(['sensitive_access_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'staff_key' => null, 'resource_type' => 'pre_enrollment_'.$section, 'resource_key' => $pre, 'action' => 'write', 'reason' => 'Preparación autorizada de prematrícula', 'ip_address' => $ip, 'occurred_at' => now()]);
                }
                $sealed = $this->cipher->encrypt($payload, $school, $pre, 1, $version);
                $now = now();
                $db->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $pre, 'academic_year_key' => $destinationYear, 'course_key' => $selection['course_key'], 'student_key' => $student, 'source_system' => 'matricula', 'source_id' => $source->enrollment_key, 'status' => 'pending', 'created_by_platform_user_uuid' => $actor, 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $pre, 'revision_number' => 1, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => $sealed['key_version'], 'recorded_by_platform_user_uuid' => $actor, 'recorded_at' => $now]);
                if ($primary) {
                    if ($account) {
                        $active = DB::table('school_memberships as m')->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')->join('users as u', 'u.id', '=', 'm.user_id')
                            ->where('m.school_id', $schoolId)->where('m.status', 'active')->where('r.role_key', 'guardian')->where('u.uuid', $account->platform_user_uuid)->where('u.status', 'active')->exists();
                        if (! $active) throw ValidationException::withMessages(['guardian' => 'Una cuenta existente requiere conciliación antes de continuar.']);
                        $link = (string) Str::ulid();
                        $db->table('gestion_pre_guardian_links')->insert(['pre_guardian_link_key' => $link, 'pre_enrollment_key' => $pre, 'revision_number' => 1, 'guardian_account_link_key' => $account->guardian_account_link_key, 'status' => 'active', 'linked_by_platform_user_uuid' => $actor, 'linked_at' => $now]);
                        $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'pre_enrollment.guardian_linked', 'target_type' => 'pre_guardian_link', 'target_key' => $link, 'metadata_json' => '{}', 'ip_address' => $ip, 'occurred_at' => $now]);
                    }
                }
                $db->table('gestion_pre_enrollment_events')->insert(['pre_event_key' => (string) Str::ulid(), 'pre_enrollment_key' => $pre, 'event_code' => 'prepared_from_enrollment', 'actor_platform_user_uuid' => $actor, 'occurred_at' => $now]);
                $created++;
            }
            $batch = (string) Str::ulid();
            $db->table('gestion_audit_events')->insert(['audit_event_key' => $batch, 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'pre_enrollment.prepared_from_enrollment', 'target_type' => 'academic_year', 'target_key' => $destinationYear, 'metadata_json' => json_encode(['source_year_key' => $sourceYear, 'count' => $created], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => now()]);

            return ['created' => $created, 'batch_key' => $batch];
        });
    }
}
