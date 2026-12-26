<?php

namespace App\Enrollment;

use App\Rules\ChileanRut;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Family access is granted only through an explicit, current school link. */
final class FamilyPreEnrollment
{
    public function __construct(private readonly PreEnrollmentCipher $cipher, private readonly string $keyVersion) {}

    public function setOpen(ConnectionInterface $db, string $year, bool $enabled, string $actor, ?string $ip): void
    {
        $db->transaction(function () use ($db, $year, $enabled, $actor, $ip): void {
            $this->lockYear($db, $year);
            $db->table('gestion_pre_enrollment_family_access')->updateOrInsert(
                ['academic_year_key' => $year],
                ['is_enabled' => $enabled, 'updated_by_platform_user_uuid' => $actor, 'updated_at' => now()]
            );
            $this->audit($db, $actor, $ip, 'pre_enrollment.family_access_changed', $year, ['enabled' => $enabled]);
        });
    }

    public function isOpen(ConnectionInterface $db, string $year): bool
    {
        return (int) $db->table('gestion_pre_enrollment_family_access')->where('academic_year_key', $year)->value('is_enabled') === 1;
    }

    /** Return only pending records explicitly linked to this account. */
    public function pending(ConnectionInterface $db, string $school, string $actor): array
    {
        $rows = $this->authorized($db, $actor)->where('access.is_enabled', 1)
            ->whereIn('p.status', ['pending', 'in_review'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('gestion_pre_enrollment_confirmations as c')->whereColumn('c.pre_enrollment_key', 'p.pre_enrollment_key'))
            ->leftJoin('gestion_courses as course', function ($join): void {
                $join->on('course.course_key', '=', 'p.course_key')->on('course.academic_year_key', '=', 'p.academic_year_key');
            })->orderBy('p.pre_enrollment_key')->limit(201)->get(['p.pre_enrollment_key', 'p.academic_year_key', 'p.course_key', 'course.name as course_name', 'course.education_level_code as course_level', 'year.year_number', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
        if ($rows->count() > 200) {
            throw ValidationException::withMessages(['records' => 'Hay demasiadas fichas vinculadas; contacta al colegio.']);
        }

        return $rows->map(function ($row) use ($school): array {
            $payload = $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $row->pre_enrollment_key, (int) $row->revision_number, $row->encryption_key_version);

            return ['key' => $row->pre_enrollment_key, 'academic_year_key' => $row->academic_year_key, 'academic_year' => (int) $row->year_number, 'course_key' => $row->course_key, 'course_name' => $row->course_name, 'course_level' => $row->course_level, 'revision_number' => (int) $row->revision_number,
                'name' => trim(implode(' ', array_filter([$payload['given_names'] ?? '', $payload['paternal_surname'] ?? '', $payload['maternal_surname'] ?? '']))),
                'first_name' => preg_split('/\s+/u', trim((string) ($payload['given_names'] ?? '')), 2)[0] ?? '',
                'paternal_surname' => (string) ($payload['paternal_surname'] ?? ''),
                'declared_sex' => in_array($payload['profile']['declared_sex'] ?? null, ['F', 'M', 'X'], true) ? $payload['profile']['declared_sex'] : null];
        })->all();
    }

    /** Count confirmed current revisions visible to this guardian, without exposing their contents. */
    public function confirmedCount(ConnectionInterface $db, string $actor): int
    {
        return $this->authorized($db, $actor)->where('access.is_enabled', 1)
            ->whereIn('p.status', ['pending', 'in_review'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('gestion_pre_enrollment_confirmations as c')
                ->whereColumn('c.pre_enrollment_key', 'p.pre_enrollment_key')->whereColumn('c.revision_number', 'r.revision_number'))
            ->distinct()->count('p.pre_enrollment_key');
    }

    /** Return the first name only for each currently authorized confirmed revision. */
    public function confirmedStudents(ConnectionInterface $db, string $school, string $actor): array
    {
        $rows = $this->authorized($db, $actor)->where('access.is_enabled', 1)
            ->whereIn('p.status', ['pending', 'in_review'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('gestion_pre_enrollment_confirmations as c')
                ->whereColumn('c.pre_enrollment_key', 'p.pre_enrollment_key')->whereColumn('c.revision_number', 'r.revision_number'))
            ->orderBy('p.pre_enrollment_key')->limit(201)
            ->get(['p.pre_enrollment_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
        if ($rows->count() > 200) {
            throw ValidationException::withMessages(['records' => 'Hay demasiadas fichas vinculadas; contacta al colegio.']);
        }

        return $rows->map(function ($row) use ($school): array {
            $payload = $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $row->pre_enrollment_key, (int) $row->revision_number, $row->encryption_key_version);
            $name = trim((string) ($payload['first_given_name'] ?? '')) ?: trim((string) ($payload['given_names'] ?? ''));

            return ['key' => $row->pre_enrollment_key, 'first_name' => preg_split('/\s+/u', $name, 2)[0] ?? ''];
        })->all();
    }

    public function read(ConnectionInterface $db, string $school, string $actor, string $key, ?string $adminYear = null): array
    {
        $query = $adminYear === null
            ? $this->authorized($db, $actor)->where('access.is_enabled', 1)
            : $db->table('gestion_pre_enrollments as p')->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
                ->where('p.academic_year_key', $adminYear)->whereNull('p.formalized_enrollment_key')
                ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)');
        $row = $query->where('p.pre_enrollment_key', $key)->whereIn('p.status', ['pending', 'in_review'])
            ->when($adminYear === null, fn ($q) => $q->whereNotExists(fn ($q) => $q->selectRaw('1')->from('gestion_pre_enrollment_confirmations as c')->whereColumn('c.pre_enrollment_key', 'p.pre_enrollment_key')))
            ->first(['p.academic_year_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
        if (! $row) {
            abort(404, 'La ficha no está disponible.');
        }
        $payload = $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $key, (int) $row->revision_number, $row->encryption_key_version);
        // Expose only fields intended for the family, not imported internals or other contacts.
        $record = array_intersect_key($payload, array_flip(['given_names', 'first_given_name', 'other_given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number', 'birth_date', 'email', 'phone', 'address_line', 'commune_code', 'region_code', 'country_code', 'profile']));
        $primary = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
        if (count($primary) !== 1 && ($adminYear === null || count($primary) > 1)) {
            throw ValidationException::withMessages(['guardian' => 'La ficha requiere revisión del colegio.']);
        }
        $record['profile'] = array_replace(is_array($record['profile'] ?? null) ? $record['profile'] : [], ['is_new_student' => false]);
        $record['guardian_contact'] = array_intersect_key($primary[0] ?? [], array_flip(['given_names', 'document_number', 'email', 'phone', 'relationship_label', 'profile']));
        $record['other_contacts'] = array_values(array_map(
            function ($contact): array {
                $visible = array_intersect_key($contact, array_flip(['given_names', 'document_number', 'email', 'phone', 'relationship_label', 'is_alternate_contact', 'is_emergency_contact', 'profile']));
                if (isset($visible['profile']) && is_array($visible['profile'])) {
                    $visible['profile'] = array_intersect_key($visible['profile'], array_flip(['declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule']));
                }

                return $visible;
            },
            array_filter($payload['guardians'] ?? [], fn ($contact) => is_array($contact) && ($contact['is_primary_contact'] ?? false) !== true)
        ));

        $courses = $db->table('gestion_courses')->where('academic_year_key', $row->academic_year_key)
            ->where('status', 'active')->whereNotNull('name')->orderBy('name')->get(['course_key', 'name'])->all();

        return ['revision_number' => (int) $row->revision_number, 'record' => $record, 'courses' => $courses];
    }

    public function confirm(ConnectionInterface $db, string $school, string $actor, string $key, int $revision, array $changes, ?string $ip): void
    {
        $this->write($db, $school, $actor, $key, $revision, $changes, $ip, true);
    }

    public function saveDraft(ConnectionInterface $db, string $school, string $actor, string $key, int $revision, array $changes, ?string $ip): int
    {
        return $this->write($db, $school, $actor, $key, $revision, $changes, $ip, false);
    }

    public function saveAdminDraft(ConnectionInterface $db, string $school, string $actor, string $key, string $year, int $revision, array $changes, ?string $ip): int
    {
        return $this->write($db, $school, $actor, $key, $revision, $changes, $ip, false, $year);
    }

    /** Sensitive sections are additionally encrypted with the separate health key. */
    public function saveSensitive(ConnectionInterface $db, string $school, string $actor, string $key, int $revision, string $section, array $data, ?string $ip, ?string $adminYear = null): int
    {
        $this->assertSensitiveSection($section);

        return $db->transaction(function () use ($db, $school, $actor, $key, $revision, $section, $ip, $data, $adminYear): int {
            $previous = null;
            if ($section === 'health' || ($section === 'declarations' && ($data['judicial_restrictions_status'] ?? null) === 'no')) {
                $previous = $this->readSensitive($db, $school, $actor, $key, $section, $ip, $adminYear, true);
            }
            if ($section === 'health') {
                foreach (['support_need_status', 'support_notes', 'pie_reported'] as $field) {
                    unset($data[$field]);
                    if (array_key_exists($field, $previous['data'] ?? [])) {
                        $data[$field] = $previous['data'][$field];
                    }
                }
            }
            if ($section === 'declarations' && ($data['judicial_restrictions_status'] ?? null) === 'no') {
                if ((string) ($previous['data']['judicial_restrictions'] ?? '') !== (string) ($data['judicial_restrictions'] ?? '')) {
                    throw ValidationException::withMessages(['judicial_restrictions' => 'Las restricciones judiciales solo se pueden editar si hay una medida de protección.']);
                }
            }
            $version = (string) config('enrollment-health.key_version', '');
            $sealed = (new HealthRecordCipher(config('enrollment-health.keys', [])))->encrypt($data, $school, $key, $key, $version, 'pre_enrollment_'.$section);
            $envelope = ['ciphertext' => base64_encode($sealed['ciphertext']), 'sha256' => $sealed['sha256'], 'key_version' => $sealed['key_version']];
            $next = $this->write($db, $school, $actor, $key, $revision, ['_sensitive_'.$section => $envelope], $ip, false, $adminYear);
            $this->sensitiveAudit($db, $actor, $key, $section, 'write', $ip);

            return $next;
        });
    }

    public function readSensitive(ConnectionInterface $db, string $school, string $actor, string $key, string $section, ?string $ip, ?string $adminYear = null, bool $includeHidden = false): array
    {
        $this->assertSensitiveSection($section);

        return $db->transaction(function () use ($db, $school, $actor, $key, $section, $ip, $adminYear, $includeHidden): array {
            if ($adminYear === null) {
                $query = $this->authorized($db, $actor)->where('p.pre_enrollment_key', $key)->where('access.is_enabled', 1)
                    ->whereIn('p.status', ['pending', 'in_review'])
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('gestion_pre_enrollment_confirmations as c')->whereColumn('c.pre_enrollment_key', 'p.pre_enrollment_key'));
            } else {
                $query = $db->table('gestion_pre_enrollments as p')->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
                    ->where('p.pre_enrollment_key', $key)->where('p.academic_year_key', $adminYear)
                    ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)');
            }
            $row = $query->first(['r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
            if (! $row) {
                abort(404, 'La ficha no está disponible.');
            }
            $payload = $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $key, (int) $row->revision_number, $row->encryption_key_version);
            $envelope = $payload['_sensitive_'.$section] ?? null;
            $data = null;
            if (is_array($envelope)) {
                $bytes = base64_decode($envelope['ciphertext'] ?? '', true);
                if ($bytes === false) {
                    throw new \RuntimeException('No se pudo verificar la sección sensible.');
                }
                $data = (new HealthRecordCipher(config('enrollment-health.keys', [])))->decrypt($bytes, $envelope['sha256'] ?? '', $school, $key, $key, $envelope['key_version'] ?? '', 'pre_enrollment_'.$section);
            }
            if ($adminYear === null && ! $includeHidden && $section === 'health' && is_array($data)) {
                unset($data['support_need_status'], $data['support_notes'], $data['pie_reported']);
            }
            $this->sensitiveAudit($db, $actor, $key, $section, 'read', $ip);

            return ['revision_number' => (int) $row->revision_number, 'data' => $data];
        });
    }

    private function assertSensitiveSection(string $section): void
    {
        if (! in_array($section, ['health', 'declarations'], true)) {
            abort(404);
        }
    }

    private function sensitiveAudit(ConnectionInterface $db, string $actor, string $key, string $section, string $action, ?string $ip): void
    {
        $db->table('gestion_sensitive_access_events')->insert(['sensitive_access_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'staff_key' => null,
            'resource_type' => 'pre_enrollment_'.$section, 'resource_key' => $key, 'action' => $action,
            'reason' => 'Revisión autorizada de prematrícula', 'ip_address' => $ip, 'occurred_at' => now()]);
    }

    /** Validate the completed revision, including separately encrypted sections. Drafts may remain incomplete. */
    private function validateConfirmation(ConnectionInterface $db, string $school, string $key, string $year, array $payload): void
    {
        $missing = [];
        $require = static function (mixed $value, string $section, string $label) use (&$missing): void {
            if (! is_string($value) || trim($value) === '' || mb_strtolower(trim($value)) === 'sin informar') {
                $missing[$section][] = $label;
            }
        };
        $legacyNames = preg_split('/\s+/u', trim((string) ($payload['given_names'] ?? '')), 2);
        $profile = is_array($payload['profile'] ?? null) ? $payload['profile'] : [];
        $structuredNames = trim((string) ($payload['first_given_name'] ?? '')) !== '';
        $require($structuredNames ? $payload['first_given_name'] : ($legacyNames[0] ?? ''), 'Datos personales', 'primer nombre');
        foreach (['paternal_surname' => 'apellido paterno', 'maternal_surname' => 'apellido materno', 'document_type' => 'documento', 'document_number' => 'número de documento', 'birth_date' => 'fecha de nacimiento'] as $field => $label) {
            $require($payload[$field] ?? null, 'Datos personales', $label);
        }
        if (! in_array($payload['document_type'] ?? null, ['rut', 'ipe', 'passport', 'other'], true)) {
            $missing['Datos personales'][] = 'tipo de documento válido';
        }
        if (! in_array($profile['declared_sex'] ?? null, ['F', 'M', 'X'], true)) {
            $missing['Datos personales'][] = 'sexo';
        }
        $require($profile['declared_nationality'] ?? null, 'Datos personales', 'nacionalidad');
        foreach (['address_line' => 'domicilio', 'region_code' => 'región', 'commune_code' => 'comuna'] as $field => $label) {
            $require($payload[$field] ?? null, 'Datos complementarios', $label);
        }
        foreach (['lives_with' => 'con quién vive', 'previous_school' => 'colegio de procedencia'] as $field => $label) {
            $require($profile[$field] ?? null, 'Datos complementarios', $label);
        }
        $count = $profile['sibling_count'] ?? null;
        if (! is_numeric($count) || (string) (int) $count !== (string) $count || (int) $count < 0 || (int) $count > 5) {
            $missing['Datos complementarios'][] = 'cantidad de hermanos (0 a 5)';
        } elseif ((int) $count > 0) {
            $available = $db->table('gestion_courses')->where('academic_year_key', $year)->where('status', 'active')->get(['course_key', 'name']);
            $keys = $profile['siblings_course_keys'] ?? null;
            if (is_array($keys)) {
                $courses = $keys;
                $allowed = $available->pluck('course_key')->all();
            } else {
                // Un texto heredado no demuestra que el apoderado haya seleccionado un curso actual.
                $allowed = [];
                $courses = [];
            }
            if ($courses && (count($courses) !== count(array_unique($courses)) || count($courses) > (int) $count || count($courses) > 5 || count(array_diff($courses, $allowed)) > 0)) {
                $missing['Datos complementarios'][] = 'cursos de hermanos del colegio';
            }
        }
        if (($payload['document_type'] ?? null) === 'rut' && validator(['run' => $payload['document_number'] ?? null], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails()) {
            $missing['Datos personales'][] = 'RUN válido';
        }
        $contacts = is_array($payload['guardians'] ?? null) ? $payload['guardians'] : [];
        foreach (['is_primary_contact' => 'Apoderado titular', 'is_alternate_contact' => 'Apoderado suplente', 'is_emergency_contact' => 'Contacto de emergencia'] as $role => $label) {
            $matches = array_values(array_filter($contacts, fn ($contact) => is_array($contact) && ($contact[$role] ?? false) === true
                && ($role !== 'is_alternate_contact' || ($contact['is_primary_contact'] ?? false) !== true)));
            if (! $matches && $role !== 'is_emergency_contact') {
                $missing[$label][] = 'datos del apoderado';
            }
            foreach ($matches as $contact) {
                if ($role === 'is_emergency_contact') {
                    $values = [$contact['given_names'] ?? '', $contact['document_number'] ?? '', $contact['relationship_label'] ?? '', $contact['phone'] ?? '', $contact['email'] ?? ''];
                    foreach (['declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule'] as $field) {
                        $values[] = $contact['profile'][$field] ?? '';
                    }
                    if (! array_filter($values, fn ($value) => is_string($value) && trim($value) !== '')) {
                        continue;
                    }
                }
                foreach (['given_names' => 'nombre completo', 'document_number' => 'RUN', 'relationship_label' => 'parentesco', 'phone' => 'teléfono'] as $field => $fieldLabel) {
                    $require($contact[$field] ?? null, $label, $fieldLabel);
                }
                foreach (['declared_nationality' => 'nacionalidad', 'address_line' => 'domicilio', 'education_level' => 'nivel de estudios', 'occupation' => 'profesión u oficio', 'work_schedule' => 'jornada laboral'] as $field => $fieldLabel) {
                    $require($contact['profile'][$field] ?? null, $label, $fieldLabel);
                }
                if (! empty($contact['document_number']) && validator(['run' => $contact['document_number']], ['run' => ['regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails()) {
                    $missing[$label][] = 'RUN válido';
                }
                if (! empty($contact['email']) && validator(['email' => $contact['email']], ['email' => ['email:rfc', 'max:255']])->fails()) {
                    $missing[$label][] = 'correo electrónico válido';
                }
            }
        }
        $sensitive = [];
        foreach (['health', 'declarations'] as $section) {
            $envelope = $payload['_sensitive_'.$section] ?? null;
            if (! is_array($envelope)) {
                $sensitive[$section] = [];

                continue;
            }
            $bytes = base64_decode($envelope['ciphertext'] ?? '', true);
            if ($bytes === false) {
                throw new \RuntimeException('No se pudo verificar la sección sensible.');
            }
            $sensitive[$section] = (new HealthRecordCipher(config('enrollment-health.keys', [])))->decrypt($bytes, $envelope['sha256'] ?? '', $school, $key, $key, $envelope['key_version'] ?? '', 'pre_enrollment_'.$section);
        }
        foreach (['allergies_status' => 'alergias', 'treatments_status' => 'tratamiento médico', 'medications_status' => 'medicamentos', 'physical_activity_status' => 'educación física'] as $field => $label) {
            if (! in_array($sensitive['health'][$field] ?? null, ['yes', 'no'], true)) {
                $missing['Salud'][] = $label;
            }
        }
        if (! in_array($sensitive['health']['health_insurance'] ?? null, ['Seguro Escolar', 'Seguro Privado'], true)) {
            $missing['Salud'][] = 'seguro de salud';
        }
        if (! in_array($sensitive['health']['insurer'] ?? null, ['FONASA', 'Isapre', 'Capredena', 'Otro'], true)) {
            $missing['Salud'][] = 'aseguradora';
        }
        foreach (['image_permission' => 'uso de imagen', 'support_network_data_permission' => 'datos para redes de apoyo', 'documentation_acknowledged' => 'documentación informada', 'judicial_restrictions_status' => 'medida de protección', 'pei_acknowledged' => 'adhesión al PEI', 'rules_acknowledged' => 'adhesión al RICE'] as $field => $label) {
            if (! in_array($sensitive['declarations'][$field] ?? null, ['yes', 'no'], true)) {
                $missing['Autorizaciones'][] = $label;
            }
        }
        if (! in_array($sensitive['declarations']['religion_option'] ?? null, ['classes', 'exemption'], true)) {
            $missing['Autorizaciones'][] = 'clases de religión';
        }
        if (($sensitive['declarations']['judicial_restrictions_status'] ?? null) === 'yes') {
            $require($sensitive['declarations']['judicial_restrictions'] ?? null, 'Autorizaciones', 'restricciones judiciales');
        }
        if ($missing) {
            $section = array_key_first($missing);
            throw ValidationException::withMessages(['record' => 'Completa '.$section.': '.implode(', ', array_unique($missing[$section])).'.']);
        }
    }

    private function documentIdentity(mixed $type, mixed $number): string
    {
        $type = (string) $type;
        $number = (string) $number;

        return $type.':'.($type === 'rut' ? ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $number)), '0') : mb_strtoupper(trim($number)));
    }

    private function write(ConnectionInterface $db, string $school, string $actor, string $key, int $revision, array $changes, ?string $ip, bool $confirm, ?string $adminYear = null): int
    {
        return $db->transaction(function () use ($db, $school, $actor, $key, $revision, $changes, $ip, $confirm, $adminYear): int {
            $year = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->value('academic_year_key');
            if (! is_string($year) || ($adminYear !== null && $year !== $adminYear)) {
                abort(404, 'La ficha no está disponible.');
            }
            // The year row serializes closing the process with confirmations.
            $this->lockYear($db, $year);
            if ($adminYear === null && ! $this->isOpen($db, $year)) {
                abort(404, 'La ficha no está disponible.');
            }
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->lockForUpdate()->first();
            $row = $adminYear === null
                ? $this->authorized($db, $actor)->where('p.pre_enrollment_key', $key)->where('access.is_enabled', 1)->first([
                    'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version', 'link.pre_guardian_link_key', 'link.guardian_account_link_key',
                ])
                : $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $key)->orderByDesc('revision_number')->first();
            if (! $pre || ! in_array($pre->status, ['pending', 'in_review'], true) || ! $row || ($adminYear !== null && ! empty($pre->formalized_enrollment_key))) {
                abort(404, 'La ficha no está disponible.');
            }
            $previousConfirmation = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $key)->where('revision_number', $revision)->first();
            $hasConfirmation = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $key)->exists();
            if ($hasConfirmation && ($adminYear === null || ! $previousConfirmation)) {
                throw ValidationException::withMessages(['record' => 'La ficha ya fue confirmada o cambió; vuelve a cargarla.']);
            }
            if ((int) $row->revision_number !== $revision) {
                throw ValidationException::withMessages(['revision_number' => 'La ficha cambió; vuelve a cargarla.']);
            }
            $payload = $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $key, $revision, $row->encryption_key_version);
            $originalPrimary = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
            $oldIdentity = $this->documentIdentity($payload['document_type'] ?? '', $payload['document_number'] ?? '');
            foreach ($changes as $field => $value) {
                if ($field === 'profile') {
                    $payload['profile'] = array_replace($payload['profile'] ?? [], $value);
                } elseif ($field === 'guardian_contact') {
                    $indices = array_keys(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
                    if (count($indices) === 0 && $adminYear !== null) {
                        $payload['guardians'][] = ['is_primary_contact' => true];
                        $indices = [array_key_last($payload['guardians'])];
                    }
                    if (count($indices) !== 1) {
                        throw ValidationException::withMessages(['guardian' => 'La ficha requiere revisión del colegio.']);
                    }
                    $index = $indices[0];
                    if (isset($value['profile'])) {
                        $payload['guardians'][$index]['profile'] = array_replace($payload['guardians'][$index]['profile'] ?? [], $value['profile']);
                        unset($value['profile']);
                    }
                    $payload['guardians'][$index] = array_replace($payload['guardians'][$index], $value);
                } elseif ($field === 'other_contacts') {
                    $primaryContacts = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
                    if (count($primaryContacts) === 0 && $adminYear !== null) {
                        $primaryContacts = [['is_primary_contact' => true]];
                    }
                    if (count($primaryContacts) !== 1) {
                        throw ValidationException::withMessages(['guardian' => 'La ficha requiere revisión del colegio.']);
                    }
                    $existingContacts = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) !== true));
                    foreach ($value as $index => &$contact) {
                        $previous = $existingContacts[$index] ?? [];
                        if (isset($contact['profile'])) {
                            $contact['profile'] = array_replace($previous['profile'] ?? [], $contact['profile']);
                        }
                        $contact = array_replace($previous, $contact);
                        $contact['is_primary_contact'] = false;
                        $contact['is_alternate_contact'] = (bool) ($contact['is_alternate_contact'] ?? false);
                        $contact['is_emergency_contact'] = (bool) ($contact['is_emergency_contact'] ?? false);
                    }
                    unset($contact);
                    $payload['guardians'] = array_merge($primaryContacts, $value);
                } else {
                    $payload[$field] = $value;
                }
            }
            if ($adminYear !== null && isset($changes['guardian_contact'])) {
                (new GuardianSchoolIdentity)->apply($db, $key, $revision, $changes['guardian_contact'], $originalPrimary[0]['document_number'] ?? null);
            }
            if (isset($changes['guardian_contact']) && array_key_exists('phone', $changes['guardian_contact'])) {
                $payload['phone'] = $changes['guardian_contact']['phone'];
            }
            if (array_key_exists('document_type', $changes) || array_key_exists('document_number', $changes)) {
                $type = (string) ($payload['document_type'] ?? '');
                $number = trim((string) ($payload['document_number'] ?? ''));
                if ($type === 'rut' && $number !== '' && validator(['run' => $number], ['run' => ['regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails()) {
                    throw ValidationException::withMessages(['document_number' => 'Revisa el RUN del estudiante.']);
                }
                $newIdentity = $this->documentIdentity($type, $number);
                if ($newIdentity !== $oldIdentity) {
                    if ($type !== '' && $number !== '') {
                        $others = $db->table('gestion_pre_enrollments as p')->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
                            ->where('p.academic_year_key', $year)->where('p.pre_enrollment_key', '!=', $key)
                            ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
                            ->get(['p.pre_enrollment_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
                        foreach ($others as $other) {
                            $otherPayload = $this->cipher->decrypt($other->payload_ciphertext, $other->payload_sha256, $school, $other->pre_enrollment_key, (int) $other->revision_number, $other->encryption_key_version);
                            if ($this->documentIdentity($otherPayload['document_type'] ?? '', $otherPayload['document_number'] ?? '') === $newIdentity) {
                                throw ValidationException::withMessages(['document_number' => 'Ya existe otra prematrícula con ese documento. Contacta al colegio.']);
                            }
                        }
                    }
                    // A reviewed identity match no longer applies to the changed document.
                    unset($payload['existing_student_key'], $payload['existing_student_review']);
                    if (isset($pre->student_key)) {
                        $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->update(['student_key' => null]);
                    }
                    $this->audit($db, $actor, $ip, 'pre_enrollment.student_document_changed', $key, ['existing_student_link_cleared' => isset($pre->student_key)]);
                }
            }
            if (array_key_exists('first_given_name', $changes) || array_key_exists('other_given_names', $changes)) {
                $first = trim((string) ($payload['first_given_name'] ?? ''));
                if ($first === '') {
                    throw ValidationException::withMessages(['first_given_name' => 'Indica el primer nombre para actualizar los nombres.']);
                }
                $payload['given_names'] = trim($first.' '.trim((string) ($payload['other_given_names'] ?? '')));
            }
            $payload['profile'] = array_replace(is_array($payload['profile'] ?? null) ? $payload['profile'] : [], ['is_new_student' => false]);
            if (isset($changes['profile']['siblings_course_keys'])) {
                $keys = $changes['profile']['siblings_course_keys'];
                $allowed = $db->table('gestion_courses')->where('academic_year_key', $year)->where('status', 'active')->whereIn('course_key', $keys)->count();
                if (count($keys) > 5 || count(array_unique($keys)) !== count($keys) || $allowed !== count($keys)) {
                    throw ValidationException::withMessages(['siblings_course_keys' => 'Selecciona cursos activos de este colegio y año.']);
                }
            }
            if ((int) ($payload['profile']['sibling_count'] ?? -1) === 0 && ($confirm || (isset($changes['profile'])
                && (array_key_exists('sibling_count', $changes['profile']) || array_key_exists('siblings_courses', $changes['profile']) || array_key_exists('siblings_course_keys', $changes['profile']))))) {
                $payload['profile']['siblings_courses'] = null;
                $payload['profile']['siblings_course_keys'] = null;
            }
            $now = now();
            if ($confirm) {
                $this->validateConfirmation($db, $school, $key, $year, $payload);
                $timezone = $db->table('gestion_installations')->where('installation_id', 1)->value('timezone') ?: 'America/Santiago';
                if (! in_array($timezone, timezone_identifiers_list(), true)) {
                    throw ValidationException::withMessages(['school' => 'La zona horaria del colegio no es válida.']);
                }
                $payload['enrolled_on'] = $now->copy()->setTimezone($timezone)->toDateString();
            }
            $next = $revision + 1;
            $encrypted = $this->cipher->encrypt($payload, $school, $key, $next, $this->keyVersion);
            $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $key, 'revision_number' => $next, 'payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256'], 'encryption_key_version' => $encrypted['key_version'], 'recorded_by_platform_user_uuid' => $actor, 'recorded_at' => $now]);
            $links = $adminYear === null ? collect([$row]) : $db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $key)->where('revision_number', $revision)->where('status', 'active')->whereNull('revoked_at')->lockForUpdate()->get();
            if ($adminYear !== null && $links->count() > 1) {
                throw ValidationException::withMessages(['guardian' => 'Hay vínculos de apoderado inconsistentes; revísalos antes de editar.']);
            }
            $newLink = null;
            foreach ($links as $link) {
                $db->table('gestion_pre_guardian_links')->where('pre_guardian_link_key', $link->pre_guardian_link_key)->update(['status' => 'revoked', 'revoked_by_platform_user_uuid' => $actor, 'revoked_at' => $now]);
                $newLink = (string) Str::ulid();
                $db->table('gestion_pre_guardian_links')->insert(['pre_guardian_link_key' => $newLink, 'pre_enrollment_key' => $key, 'revision_number' => $next, 'guardian_account_link_key' => $link->guardian_account_link_key, 'status' => 'active', 'linked_by_platform_user_uuid' => $actor, 'linked_at' => $now]);
            }
            if ($confirm) {
                $db->table('gestion_pre_enrollment_confirmations')->insert(['pre_confirmation_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'revision_number' => $next, 'guardian_account_link_key' => $row->guardian_account_link_key, 'student_guardian_key' => null, 'pre_guardian_link_key' => $newLink, 'confirmed_by_platform_user_uuid' => $actor, 'confirmed_at' => $now]);
            }
            if ($adminYear !== null && $previousConfirmation) {
                // The previous confirmation remains immutable; the administrator confirms only the edited revision.
                $db->table('gestion_pre_enrollment_confirmations')->insert(['pre_confirmation_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'revision_number' => $next, 'guardian_account_link_key' => null, 'student_guardian_key' => null, 'pre_guardian_link_key' => null, 'confirmed_by_platform_user_uuid' => $actor, 'confirmed_at' => $now]);
            }
            $event = $adminYear !== null ? ($previousConfirmation ? 'admin_confirmed_revision_edited' : 'admin_draft_saved') : ($confirm ? 'guardian_confirmed' : 'guardian_draft_saved');
            $db->table('gestion_pre_enrollment_events')->insert(['pre_event_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'event_code' => $event, 'actor_platform_user_uuid' => $actor, 'occurred_at' => $now]);
            $this->audit($db, $actor, $ip, 'pre_enrollment.'.$event, $key, ['revision_number' => $next]);

            return $next;
        });
    }

    private function authorized(ConnectionInterface $db, string $actor): mixed
    {
        return $db->table('gestion_pre_enrollments as p')
            ->join('gestion_academic_years as year', function ($join): void {
                $join->on('year.academic_year_key', '=', 'p.academic_year_key')->whereIn('year.status', ['preparation', 'active']);
            })
            ->join('gestion_pre_enrollment_family_access as access', 'access.academic_year_key', '=', 'p.academic_year_key')
            ->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
            ->join('gestion_pre_guardian_links as link', function ($join): void {
                $join->on('link.pre_enrollment_key', '=', 'p.pre_enrollment_key')->on('link.revision_number', '=', 'r.revision_number')->where('link.status', '=', 'active')->whereNull('link.revoked_at');
            })->join('gestion_guardian_account_links as account', function ($join) use ($actor): void {
                $join->on('account.guardian_account_link_key', '=', 'link.guardian_account_link_key')->where('account.platform_user_uuid', '=', $actor)->where('account.status', '=', 'active')->whereNull('account.revoked_at');
            })->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
            ->where(fn ($q) => StudentGuardianAccess::excludeBlocked($q, $db, 'p.student_key', 'account.platform_user_uuid'))
            ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                ->where('closure.status', 'closed')->where(fn ($years) => $years->whereColumn('closure.source_year_key', 'p.academic_year_key')->orWhere(fn ($other) => $other->whereColumn('closure.destination_year_key', 'p.academic_year_key')))))
            ->where(function ($q): void {
                $q->whereNotExists(function ($w): void {
                    $w->selectRaw('1')->from('gestion_enrollments as w')->whereColumn('w.student_key', 'p.student_key')
                        ->whereColumn('w.academic_year_key', 'p.academic_year_key')->where('w.status', 'withdrawn');
                })->orWhereExists(function ($a): void {
                    $a->selectRaw('1')->from('gestion_enrollments as a')->whereColumn('a.student_key', 'p.student_key')
                        ->whereColumn('a.academic_year_key', 'p.academic_year_key')->whereIn('a.status', ['active', 'enrolled']);
                });
            });
    }

    private function lockYear(ConnectionInterface $db, string $year): void
    {
        if (! $db->table('gestion_academic_years')->where('academic_year_key', $year)->whereIn('status', ['preparation', 'active'])->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['academic_year_key' => 'El año escolar no está disponible.']);
        }
        PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
    }

    private function audit(ConnectionInterface $db, string $actor, ?string $ip, string $action, string $key, array $metadata): void
    {
        $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => $action, 'target_type' => 'pre_enrollment', 'target_key' => $key, 'metadata_json' => json_encode($metadata, JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => now()]);
    }
}
