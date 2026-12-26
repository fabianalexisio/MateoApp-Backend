<?php

namespace App\Enrollment;

use App\Rules\ChileanRut;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Imports candidate records without creating people or official enrollments. */
final class PreEnrollmentImport
{
    public function __construct(private readonly PreEnrollmentCipher $cipher, private readonly string $keyVersion) {}

    public function assess(ConnectionInterface $db, array $data, string $school): array
    {
        $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->whereIn('status', ['preparation', 'active'])->first();
        if (! $year) {
            throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar disponible.']);
        }
        $courses = $db->table('gestion_courses')->where('academic_year_key', $year->academic_year_key)->where('status', 'active')
            ->get(['course_key', 'grade_code', 'name'])
            ->reject(function (object $course): bool {
                $name = mb_strtolower(str_replace(['í', 'Í', '-', ' '], ['i', 'i', '', ''], $course->name ?? ''));

                return strtolower(trim($course->grade_code ?? '')) === 'nt1' || str_contains($name, 'prekinder');
            })->pluck('course_key')->all();
        $people = [];
        foreach ($db->table('gestion_people')->whereNotNull('document_type')->whereNotNull('document_number')->cursor(['person_key', 'given_names', 'paternal_surname', 'maternal_surname', 'birth_date', 'phone', 'document_type', 'document_number']) as $person) {
            $people[$this->identity($person->document_type, $person->document_number)][] = $person;
        }
        $existing = [];
        // Decrypt only this school's current snapshots; duplicate detection must include earlier batches.
        $snapshots = $db->table('gestion_pre_enrollments as p')->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
            ->where('p.academic_year_key', $year->academic_year_key)
            ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
            ->get(['p.source_system', 'p.source_id', 'p.pre_enrollment_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
        $existingSources = [];
        foreach ($snapshots as $snapshot) {
            $existingSources[$snapshot->source_system.'|'.$snapshot->source_id] = true;
            $payload = $this->cipher->decrypt($snapshot->payload_ciphertext, $snapshot->payload_sha256, $school, $snapshot->pre_enrollment_key, (int) $snapshot->revision_number, $snapshot->encryption_key_version);
            $existing[$this->identity($payload['document_type'], $payload['document_number'])] = true;
        }
        $seenDocuments = [];
        $seenSources = [];
        $results = [];
        foreach ($data['rows'] as $index => $row) {
            $rules = [
                'source_id' => ['required', 'string', 'max:80', 'regex:/\S/u'],
                'given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'paternal_surname' => ['nullable', 'string', 'max:100'], 'maternal_surname' => ['nullable', 'string', 'max:100'],
                'document_type' => ['required', 'in:rut,ipe,passport,other'], 'document_number' => ['required', 'string', 'max:30', 'regex:/\S/u'],
                'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'address_line' => ['nullable', 'string', 'max:255'], 'commune_code' => ['nullable', 'string', 'max:30'], 'region_code' => ['nullable', 'string', 'max:30'], 'country_code' => ['nullable', 'string', 'max:3'],
                'course_key' => ['required', 'ulid'], 'enrolled_on' => ['nullable', 'date_format:Y-m-d'], 'started_on' => ['nullable', 'date_format:Y-m-d'],
                'source_status' => ['required', 'in:active,withdrawn'],
                'existing_student_key' => ['nullable', 'ulid'],
                'existing_student_review' => ['nullable', 'regex:/\A[0-9a-f]{64}\z/'],
                'guardians' => ['nullable', 'array', 'max:3'],
                'guardians.*' => ['array:given_names,document_number,phone,relationship_label,effective_from,is_primary_contact,is_alternate_contact,is_emergency_contact,profile,existing_person_key,existing_person_review'],
                'guardians.*.existing_person_key' => ['nullable', 'ulid'],
                'guardians.*.existing_person_review' => ['nullable', 'regex:/\A[0-9a-f]{64}\z/'],
                'guardians.*.given_names' => ['nullable', 'string', 'max:160'],
                'guardians.*.document_number' => ['nullable', 'string', 'max:30'],
                'guardians.*.phone' => ['nullable', 'string', 'max:40'], 'guardians.*.relationship_label' => ['nullable', 'string', 'max:80'],
                'guardians.*.effective_from' => ['nullable', 'date_format:Y-m-d'],
                'guardians.*.is_primary_contact' => ['required', 'boolean'], 'guardians.*.is_alternate_contact' => ['required', 'boolean'], 'guardians.*.is_emergency_contact' => ['required', 'boolean'],
                'guardians.*.profile' => ['nullable', 'array:declared_nationality,address_line,education_level,occupation,work_schedule'],
                'guardians.*.profile.*' => ['nullable', 'string', 'max:255'],
                'profile' => ['nullable', 'array:declared_sex,declared_nationality,declared_commune,previous_school,lives_with,sibling_count,siblings_courses,is_new_student'],
                'profile.declared_sex' => ['nullable', 'string', 'max:30'], 'profile.declared_nationality' => ['nullable', 'string', 'max:100'],
                'profile.declared_commune' => ['nullable', 'string', 'max:100'], 'profile.previous_school' => ['nullable', 'string', 'max:160'],
                'profile.lives_with' => ['nullable', 'string', 'max:160'], 'profile.sibling_count' => ['nullable', 'integer', 'min:0', 'max:65535'],
                'profile.siblings_courses' => ['nullable', 'string', 'max:160'], 'profile.is_new_student' => ['nullable', 'boolean'],
            ];
            $errors = [];
            $warnings = [];
            if (validator($row, $rules)->fails()) {
                $errors[] = 'Revisa los datos y el formato de la fila.';
            }
            if (isset($row['guardians']) && (! is_array($row['guardians']) || ! array_is_list($row['guardians']))) {
                $errors[] = 'Los contactos deben enviarse como una lista.';
            }
            if (! in_array($row['course_key'] ?? null, $courses, true)) {
                $errors[] = 'El curso no está activo en el año de destino o no admite prematrícula.';
            }
            if (($row['source_status'] ?? null) !== 'active') {
                $errors[] = 'El estado de origen requiere revisión; no se presume continuidad.';
            }
            if (($row['document_type'] ?? null) === 'rut' && validator(['run' => $row['document_number'] ?? null], ['run' => ['required', new ChileanRut]])->fails()) {
                $errors[] = 'El RUN no es válido.';
            }
            $source = is_string($row['source_id'] ?? null) ? trim($row['source_id']) : '';
            $identity = is_string($row['document_type'] ?? null) && is_string($row['document_number'] ?? null) ? $this->identity($row['document_type'], $row['document_number']) : '';
            $matches = [];
            if ($source !== '' && (isset($seenSources[$source]) || isset($existingSources[$data['source_system'].'|'.$source]))) {
                $errors[] = 'El identificador de origen está duplicado.';
            }
            if ($identity !== '' && (isset($seenDocuments[$identity]) || isset($existing[$identity]))) {
                $errors[] = 'El documento ya está en una prematrícula o se repite en el lote.';
            }
            $candidates = $people[$identity] ?? [];
            if (count($candidates) > 1) {
                $errors[] = 'Hay varias personas con este documento; corrige la duplicación antes de continuar.';
            } elseif (count($candidates) === 1) {
                $person = $candidates[0];
                $students = $db->table('gestion_students')->where('person_key', $person->person_key)->get(['student_key', 'status']);
                if ($students->count() !== 1 || $students[0]->status !== 'active') {
                    $errors[] = 'La persona existente no tiene una ficha de estudiante activa única; requiere revisión.';
                } else {
                    $student = $students[0];
                    $token = $this->reviewToken([$student->student_key, $student->status, $identity, $this->personName($person), $this->rowName($row), $person->birth_date, $row['birth_date'] ?? null]);
                    $confirmed = ($row['existing_student_key'] ?? null) === $student->student_key && ($row['existing_student_review'] ?? null) === $token;
                    $matches[] = ['kind' => 'student', 'index' => null, 'key' => $student->student_key, 'review_token' => $token, 'document_number' => $person->document_number, 'existing_name' => $this->personName($person), 'incoming_name' => $this->rowName($row), 'existing_birth_date' => $person->birth_date, 'incoming_birth_date' => $row['birth_date'] ?? null, 'existing_phone' => null, 'incoming_phone' => null, 'confirmed' => $confirmed];
                    if (! $confirmed) {
                        $errors[] = 'Confirma si la ficha existente corresponde al estudiante del archivo.';
                    }
                    if ($db->table('gestion_enrollments')->where('student_key', $student->student_key)->where('academic_year_key', $year->academic_year_key)->whereIn('status', ['active', 'enrolled'])->exists()) {
                        $errors[] = 'El estudiante ya tiene una matrícula activa en el año de destino.';
                    }
                }
            } elseif (! empty($row['existing_student_key'])) {
                $errors[] = 'La ficha seleccionada ya no coincide con el documento; revisa nuevamente.';
            }
            $rowGuardianIds = [];
            foreach (is_array($row['guardians'] ?? null) ? $row['guardians'] : [] as $guardianIndex => $guardian) {
                if (! is_array($guardian)) {
                    continue;
                }
                $label = 'Contacto '.($guardianIndex + 1);
                $document = is_string($guardian['document_number'] ?? null) ? trim($guardian['document_number']) : '';
                $name = is_string($guardian['given_names'] ?? null) ? trim($guardian['given_names']) : '';
                if ($name === '' || $document === '') {
                    $warnings[] = $label.': falta nombre o RUN; completar después.';
                }
                if ($document === '' || validator(['run' => $document], ['run' => ['required', new ChileanRut]])->fails()) {
                    if ($document !== '') {
                        $warnings[] = $label.': el RUN requiere revisión.';
                    }
                    if (! empty($guardian['existing_person_key']) || ! empty($guardian['existing_person_review'])) {
                        $errors[] = $label.': no se puede confirmar una ficha sin un RUN válido.';
                    }

                    continue;
                }
                $guardianIdentity = $this->identity('rut', $guardian['document_number']);
                if ($guardianIdentity === $identity) {
                    $warnings[] = $label.': el RUN coincide con el estudiante y requiere revisión.';
                    if (! empty($guardian['existing_person_key']) || ! empty($guardian['existing_person_review'])) {
                        $errors[] = $label.': no se puede confirmar la ficha del estudiante como contacto.';
                    }

                    continue;
                }
                if (isset($rowGuardianIds[$guardianIdentity])) {
                    $warnings[] = $label.': el RUN aparece en otro contacto; revisar sus datos.';
                }
                $rowGuardianIds[$guardianIdentity] = true;
                $guardianCandidates = $people[$guardianIdentity] ?? [];
                $hasSelectedPerson = ! empty($guardian['existing_person_key']) || ! empty($guardian['existing_person_review']);
                if (! $hasSelectedPerson) {
                    if (count($guardianCandidates) > 1) {
                        $warnings[] = $label.': hay varias personas con este RUN; revisa su identidad antes de vincular una cuenta.';
                    }

                    continue;
                }
                if (count($guardianCandidates) > 1) {
                    $errors[] = 'Hay varias personas con el RUN de un apoderado; corrige la duplicación.';
                } elseif (count($guardianCandidates) === 1) {
                    $person = $guardianCandidates[0];
                    $incomingName = is_string($guardian['given_names'] ?? null) ? trim($guardian['given_names']) : '';
                    $incomingPhone = is_string($guardian['phone'] ?? null) ? $guardian['phone'] : null;
                    $token = $this->reviewToken([$person->person_key, $guardianIdentity, $this->personName($person), $person->phone, $incomingName, $incomingPhone]);
                    $confirmed = ($guardian['existing_person_key'] ?? null) === $person->person_key && ($guardian['existing_person_review'] ?? null) === $token;
                    $matches[] = ['kind' => 'guardian', 'index' => $guardianIndex, 'key' => $person->person_key, 'review_token' => $token, 'document_number' => $person->document_number, 'existing_name' => $this->personName($person), 'incoming_name' => $incomingName, 'existing_phone' => $person->phone, 'incoming_phone' => $incomingPhone, 'confirmed' => $confirmed];
                    if (! $confirmed) {
                        $errors[] = 'Confirma la ficha existente del apoderado '.($guardianIndex + 1).'.';
                    }
                } elseif (! empty($guardian['existing_person_key'])) {
                    $errors[] = 'La ficha seleccionada del apoderado ya no coincide con el RUN.';
                }
            }
            if ($source !== '') {
                $seenSources[$source] = true;
            }
            if ($identity !== '') {
                $seenDocuments[$identity] = true;
            }
            $results[] = ['row' => $index + 1, 'issues' => array_values(array_unique($errors)), 'warnings' => array_values(array_unique($warnings)), 'matches' => $matches];
        }

        return ['rows' => $results, 'total' => count($results), 'requires_review' => count(array_filter($results, fn ($row) => $row['issues'] !== [])), 'writes_performed' => false];
    }

    public function import(ConnectionInterface $db, array $data, string $school, string $actor, ?string $ip): array
    {
        return $db->transaction(function () use ($db, $data, $school, $actor, $ip): array {
            $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
            $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->lockForUpdate()->first();
            PreEnrollmentAnnualReconciliation::assertOpen($db, $data['academic_year_key']);
            $courseKeys = array_values(array_unique(array_filter(array_column($data['rows'], 'course_key'), 'is_string')));
            sort($courseKeys);
            $db->table('gestion_courses')->whereIn('course_key', $courseKeys)->orderBy('course_key')->lockForUpdate()->get();
            $studentKeys = array_values(array_unique(array_filter(array_column($data['rows'], 'existing_student_key'), 'is_string')));
            sort($studentKeys);
            $students = $db->table('gestion_students')->whereIn('student_key', $studentKeys)->orderBy('student_key')->lockForUpdate()->get(['person_key']);
            $personKeys = $students->pluck('person_key')->all();
            foreach ($data['rows'] as $row) {
                foreach (is_array($row['guardians'] ?? null) ? $row['guardians'] : [] as $guardian) {
                    if (is_array($guardian) && is_string($guardian['existing_person_key'] ?? null)) {
                        $personKeys[] = $guardian['existing_person_key'];
                    }
                }
            }
            $personKeys = array_values(array_unique($personKeys));
            sort($personKeys);
            $db->table('gestion_people')->whereIn('person_key', $personKeys)->orderBy('person_key')->lockForUpdate()->get();
            $assessment = $this->assess($db, $data, $school);
            if ($assessment['requires_review']) {
                throw ValidationException::withMessages(['rows' => 'El lote tiene observaciones o cambió; vuelve a revisarlo.']);
            }
            $now = now();
            $batch = (string) Str::ulid();
            foreach ($data['rows'] as $row) {
                $key = (string) Str::ulid();
                $row['profile'] = array_replace(is_array($row['profile'] ?? null) ? $row['profile'] : [], ['is_new_student' => false]);
                $encrypted = $this->cipher->encrypt($row, $school, $key, 1, $this->keyVersion);
                $db->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $key, 'academic_year_key' => $data['academic_year_key'], 'course_key' => $row['course_key'], 'student_key' => $row['existing_student_key'] ?? null, 'source_system' => $data['source_system'], 'source_id' => trim($row['source_id']), 'source_course_label' => $data['source_course_label'] ?? null, 'source_enrolled_on' => ($row['enrolled_on'] ?? null) ?: null, 'status' => 'pending', 'created_by_platform_user_uuid' => $actor, 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $key, 'revision_number' => 1, 'payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256'], 'encryption_key_version' => $encrypted['key_version'], 'recorded_by_platform_user_uuid' => $actor, 'recorded_at' => $now]);
                $db->table('gestion_pre_enrollment_events')->insert(['pre_event_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'event_code' => 'imported', 'actor_platform_user_uuid' => $actor, 'occurred_at' => $now]);
            }
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'pre_enrollment.imported', 'target_type' => 'import_batch', 'target_key' => $batch, 'metadata_json' => json_encode(['rows' => count($data['rows'])], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => $now]);

            return ['batch_key' => $batch, 'imported' => count($data['rows'])];
        });
    }

    private function identity(string $type, string $number): string
    {
        $number = $type === 'rut' ? ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $number)), '0') : mb_strtoupper(trim($number));

        return $type.':'.$number;
    }

    private function personName(object $person): string
    {
        return implode(' ', array_filter([$person->given_names, $person->paternal_surname, $person->maternal_surname]));
    }

    private function rowName(array $row): string
    {
        return implode(' ', array_filter([$row['given_names'] ?? null, $row['paternal_surname'] ?? null, $row['maternal_surname'] ?? null], 'is_string'));
    }

    private function reviewToken(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
