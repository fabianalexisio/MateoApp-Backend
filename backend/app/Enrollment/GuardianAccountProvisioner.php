<?php

namespace App\Enrollment;

use App\CatalogAudit;
use App\Rules\ChileanRut;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Creates disabled catalog accounts first, then activates only after school commit. */
final class GuardianAccountProvisioner
{
    public function __construct(private readonly PreEnrollmentCipher $cipher) {}

    /** Crea una cuenta para el contacto principal de una matrícula vigente. */
    public function createForEnrollment(ConnectionInterface $db, int $schoolId, string $year, string $enrollmentKey, string $today, string $username, string $password, int $actorId, string $actorUuid, ?string $ip): array
    {
        $username = Str::lower(trim($username));
        $uuid = null;
        $db->transaction(function () use ($db, $schoolId, $year, $enrollmentKey, $today, $username, $password, $actorId, $actorUuid, $ip, &$uuid): void {
            if (! $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['school' => 'La instalación del colegio no está disponible.']);
            }
            $service = new EnrollmentGuardianAccounts;
            $guardian = $service->primary($db, $year, $enrollmentKey, $today, true);
            if (trim((string) $guardian->given_names) === '') {
                throw ValidationException::withMessages(['guardian' => 'El apoderado principal necesita un nombre para crear su cuenta.']);
            }
            $run = trim((string) ($guardian->document_number ?? ''));
            if ($guardian->document_type !== 'rut' || Validator::make(['run' => $run], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails()) {
                throw ValidationException::withMessages(['guardian' => 'El apoderado principal necesita un RUN válido para crear su cuenta.']);
            }
            $normalize = static fn ($value): string => ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', (string) $value)), '0');
            $matches = $db->table('gestion_people')->where('document_type', 'rut')->get(['person_key', 'document_number'])
                ->filter(fn ($person) => $normalize($person->document_number) === $normalize($run));
            if ($matches->count() !== 1 || $matches->first()->person_key !== $guardian->person_key) {
                throw ValidationException::withMessages(['guardian' => 'La identidad del apoderado requiere conciliación.']);
            }
            self::validatePassword($run, $password);
            $existing = $service->verifiedAccount($db, $guardian->guardian_key, true);
            $pending = DB::table('users')->whereRaw('LOWER(username) = ?', [$username])->where('status', 'disabled')->first(['uuid']);
            if ($existing && (! $pending || $pending->uuid !== $existing->platform_user_uuid)) {
                throw ValidationException::withMessages(['guardian' => 'El apoderado ya tiene una cuenta verificada.']);
            }
            $uuid = $this->stage($schoolId, $enrollmentKey, $username, $password, $guardian->given_names, $actorId, $ip, 'enrollment_key');
            if (! $existing) {
                $now = now();
                $db->table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => (string) Str::ulid(), 'guardian_key' => $guardian->guardian_key, 'platform_user_uuid' => $uuid, 'status' => 'active', 'verified_by_platform_user_uuid' => $actorUuid, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actorUuid, 'actor_staff_key' => null, 'action' => 'enrollment.guardian_account_created', 'target_type' => 'enrollment', 'target_key' => $enrollmentKey, 'metadata_json' => '{}', 'ip_address' => $ip, 'occurred_at' => $now]);
            }
        });
        $this->activate($schoolId, $uuid, $actorId, $ip);

        return ['account_uuid' => $uuid];
    }

    public function create(ConnectionInterface $db, int $schoolId, string $schoolUuid, string $year, string $preKey, int $revision, string $username, string $password, int $actorId, string $actorUuid, ?string $ip, ?string $guardianName = null): array
    {
        $username = Str::lower(trim($username));
        $userUuid = null;
        $result = $db->transaction(function () use ($db, $schoolId, $schoolUuid, $year, $preKey, $revision, $username, $password, $actorId, $actorUuid, $ip, $guardianName, &$userUuid): array {
            // A school-wide lock serializes competing attempts for siblings with the same RUN.
            if (! $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['school' => 'La instalación del colegio no está disponible.']);
            }
            $db->table('gestion_academic_years')->where('academic_year_key', $year)->lockForUpdate()->first();
            PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $preKey)->where('academic_year_key', $year)->lockForUpdate()->first();
            $snapshot = $pre && $pre->status !== 'not_continuing' ? $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $preKey)->orderByDesc('revision_number')->first() : null;
            if (! $snapshot || (int) $snapshot->revision_number !== $revision) {
                throw ValidationException::withMessages(['revision_number' => 'La ficha no está disponible o cambió; vuelve a cargarla.']);
            }
            $payload = $this->cipher->decrypt($snapshot->payload_ciphertext, $snapshot->payload_sha256, $schoolUuid, $preKey, $revision, $snapshot->encryption_key_version);
            $primary = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
            $run = trim((string) ($primary[0]['document_number'] ?? ''));
            $name = trim((string) $guardianName) ?: trim((string) ($primary[0]['given_names'] ?? ''));
            if (count($primary) > 1 || $name === '' || mb_strlen($name) > 150) {
                throw ValidationException::withMessages(['guardian' => 'Indica el nombre del apoderado y revisa que exista un solo contacto principal.']);
            }
            $validRun = count($primary) === 1 && ! Validator::make(['run' => $run], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails();
            if (! $validRun) {
                $run = '';
            }
            self::validatePassword($run, $password);
            $normalize = static fn ($v): string => ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', (string) $v)), '0');
            $matches = $validRun ? $db->table('gestion_people')->where('document_type', 'rut')->get(['person_key', 'document_number'])->filter(fn ($p) => $normalize($p->document_number) === $normalize($run))->values() : collect();
            if ($matches->count() > 1) {
                throw ValidationException::withMessages(['guardian' => 'Hay personas duplicadas con este RUN; se requiere conciliación.']);
            }
            $personKey = $matches->first()->person_key ?? null;
            $guardianKey = $personKey ? $db->table('gestion_guardians')->where('person_key', $personKey)->value('guardian_key') : null;
            $attachPrimary = false;
            if ($pre->status === 'formalized') {
                $contacts = $db->table('gestion_student_guardians as sg')
                    ->join('gestion_guardians as g', 'g.guardian_key', '=', 'sg.guardian_key')
                    ->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')
                    ->where('sg.student_key', $pre->student_key ?? '')
                    ->where('sg.is_primary_contact', true)
                    ->whereNull('sg.effective_until')
                    ->lockForUpdate()->get(['g.guardian_key', 'p.person_key', 'p.document_number']);
                if ($contacts->isEmpty() && count($primary) === 0 && ! empty($pre->student_key)) {
                    $attachPrimary = true;
                } elseif ($contacts->count() !== 1) {
                    throw ValidationException::withMessages(['guardian' => 'Revisa el apoderado principal asociado a la matrícula antes de crear su cuenta.']);
                } else {
                    $contact = $contacts->first();
                    if (($personKey && $personKey !== $contact->person_key)
                        || ($validRun && $contact->document_number && $normalize($run) !== $normalize($contact->document_number))) {
                        throw ValidationException::withMessages(['guardian' => 'El RUN no coincide con el apoderado principal de la matrícula; se requiere conciliación.']);
                    }
                    $personKey = $contact->person_key;
                    $guardianKey = $contact->guardian_key;
                }
            }
            $existingLink = $db->table('gestion_pre_guardian_links as l')->join('gestion_guardian_account_links as a', 'a.guardian_account_link_key', '=', 'l.guardian_account_link_key')
                ->join('gestion_guardians as g', 'g.guardian_key', '=', 'a.guardian_key')->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')
                ->where('l.pre_enrollment_key', $preKey)->where('l.revision_number', $revision)->where('l.status', 'active')
                ->when($validRun, fn ($query) => $query->where('a.guardian_key', $guardianKey), fn ($query) => $query->whereNull('p.document_number'))
                ->where('a.status', 'active')->whereNull('a.revoked_at')
                ->first(['l.pre_guardian_link_key', 'a.platform_user_uuid']);
            $pending = DB::table('users')->whereRaw('LOWER(username) = ?', [$username])->where('status', 'disabled')->first(['uuid']);
            if ($existingLink && $pending && $pending->uuid === $existingLink->platform_user_uuid) {
                $userUuid = $this->stage($schoolId, $preKey, $username, $password, $name, $actorId, $ip);

                $accountLink = $db->table('gestion_pre_guardian_links')->where('pre_guardian_link_key', $existingLink->pre_guardian_link_key)->value('guardian_account_link_key');
                if ($validRun) {
                    $this->linkOtherChildren($db, $schoolUuid, $year, $preKey, $run, $accountLink, $actorUuid, $ip);
                }

                return ['account_uuid' => $userUuid, 'guardian_link_key' => $existingLink->pre_guardian_link_key];
            }
            if ($guardianKey && $db->table('gestion_guardian_account_links')->where('guardian_key', $guardianKey)->where('status', 'active')->whereNull('revoked_at')->exists()) {
                throw ValidationException::withMessages(['guardian' => 'Ya existe una cuenta verificada; utiliza la vinculación existente.']);
            }
            if ($db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $preKey)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['guardian' => 'La ficha ya tiene un vínculo activo.']);
            }
            $userUuid = $this->stage($schoolId, $preKey, $username, $password, $name, $actorId, $ip);
            $now = now();
            if (! $personKey) {
                $personKey = (string) Str::ulid();
                $db->table('gestion_people')->insert(['person_key' => $personKey, 'document_type' => $validRun ? 'rut' : null, 'document_number' => $validRun ? $run : null, 'given_names' => $name, 'created_at' => $now, 'updated_at' => $now]);
            }
            if (! $guardianKey) {
                $guardianKey = (string) Str::ulid();
                $db->table('gestion_guardians')->insert(['guardian_key' => $guardianKey, 'person_key' => $personKey, 'created_at' => $now, 'updated_at' => $now]);
            }
            if ($attachPrimary) {
                $db->table('gestion_student_guardians')->insert(['student_guardian_key' => (string) Str::ulid(), 'student_key' => $pre->student_key, 'guardian_key' => $guardianKey, 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false, 'effective_from' => $now->toDateString(), 'created_at' => $now]);
            }
            $accountLink = (string) Str::ulid();
            $db->table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => $accountLink, 'guardian_key' => $guardianKey, 'platform_user_uuid' => $userUuid, 'status' => 'active', 'verified_by_platform_user_uuid' => $actorUuid, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $link = (string) Str::ulid();
            $db->table('gestion_pre_guardian_links')->insert(['pre_guardian_link_key' => $link, 'pre_enrollment_key' => $preKey, 'revision_number' => $revision, 'guardian_account_link_key' => $accountLink, 'status' => 'active', 'linked_by_platform_user_uuid' => $actorUuid, 'linked_at' => $now]);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actorUuid, 'actor_staff_key' => null, 'action' => 'pre_enrollment.guardian_account_created', 'target_type' => 'pre_guardian_link', 'target_key' => $link, 'metadata_json' => json_encode(['identity_incomplete' => ! $validRun]), 'ip_address' => $ip, 'occurred_at' => $now]);
            if ($validRun) {
                $this->linkOtherChildren($db, $schoolUuid, $year, $preKey, $run, $accountLink, $actorUuid, $ip);
            }

            return ['account_uuid' => $userUuid, 'guardian_link_key' => $link];
        });
        $this->activate($schoolId, $userUuid, $actorId, $ip);

        return $result;
    }

    /** Solo enlaza fichas vigentes del mismo año sin historial de vínculos. */
    private function linkOtherChildren(ConnectionInterface $db, string $school, string $year, string $createdFor, string $run, string $accountLink, string $actor, ?string $ip): void
    {
        $normalize = static fn ($value): string => ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', (string) $value)), '0');
        $records = $db->table('gestion_pre_enrollments')->where('academic_year_key', $year)
            ->whereIn('status', ['pending', 'in_review'])->where('pre_enrollment_key', '<>', $createdFor)
            ->orderBy('pre_enrollment_key')->limit(5001)->lockForUpdate()->get(['pre_enrollment_key']);
        if ($records->count() > 5000) {
            throw ValidationException::withMessages(['guardian' => 'El año supera el límite de vinculación disponible.']);
        }
        foreach ($records as $record) {
            $key = $record->pre_enrollment_key;
            // Una desvinculación anterior debe respetarse y resolverse manualmente.
            if ($db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $key)->exists()) {
                continue;
            }
            $snapshot = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $key)->orderByDesc('revision_number')->first();
            if (! $snapshot) {
                continue;
            }
            $payload = $this->cipher->decrypt($snapshot->payload_ciphertext, $snapshot->payload_sha256, $school, $key, (int) $snapshot->revision_number, $snapshot->encryption_key_version);
            $primary = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
            $candidate = trim((string) ($primary[0]['document_number'] ?? ''));
            if (count($primary) !== 1 || trim((string) ($primary[0]['given_names'] ?? '')) === '' ||
                Validator::make(['run' => $candidate], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails() ||
                $normalize($candidate) !== $normalize($run)) {
                continue;
            }
            $link = (string) Str::ulid();
            $now = now();
            $db->table('gestion_pre_guardian_links')->insert(['pre_guardian_link_key' => $link, 'pre_enrollment_key' => $key, 'revision_number' => (int) $snapshot->revision_number, 'guardian_account_link_key' => $accountLink, 'status' => 'active', 'linked_by_platform_user_uuid' => $actor, 'linked_at' => $now]);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'pre_enrollment.guardian_linked', 'target_type' => 'pre_guardian_link', 'target_key' => $link, 'metadata_json' => '{}', 'ip_address' => $ip, 'occurred_at' => $now]);
        }
    }

    /** El RUN procede siempre de la revisión verificada, nunca del cliente. */
    public static function validatePassword(string $run, string $password): void
    {
        $compactRun = strtoupper((string) preg_replace('/[^0-9kK]/', '', $run));
        $generatedPrefix = ltrim(substr($compactRun, 0, -1), '0').'-';
        $isGenerated = $generatedPrefix !== '-' && str_starts_with($password, $generatedPrefix)
            && preg_match('/\A[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{6}\z/', substr($password, strlen($generatedPrefix))) === 1;
        if (! $isGenerated && Validator::make(['password' => $password], ['password' => ['required', 'string', Password::min(14)->mixedCase()->numbers()->symbols()]])->fails()) {
            throw ValidationException::withMessages(['password' => 'Usa la contraseña generada o una contraseña de al menos 14 caracteres con mayúsculas, minúsculas, números y símbolos.']);
        }
    }

    private function stage(int $schoolId, string $preKey, string $username, string $password, string $name, int $actorId, ?string $ip, string $sourceField = 'pre_enrollment_key'): string
    {
        try {
            return DB::transaction(function () use ($schoolId, $preKey, $username, $password, $name, $actorId, $ip, $sourceField): string {
                $existing = DB::table('users')->whereRaw('LOWER(username) = ?', [$username])->lockForUpdate()->first();
                if ($existing) {
                    $audit = DB::table('audit_events')->where('school_id', $schoolId)->where('action', 'guardian.account_provisioning_started')->where('target_id', $existing->uuid)->latest('id')->first();
                    $metadata = $audit ? json_decode($audit->metadata ?? '{}', true) : [];
                    if ($existing->status === 'disabled' && ($metadata[$sourceField] ?? null) === $preKey && Hash::check($password, $existing->password)) {
                        return $existing->uuid;
                    }
                    throw ValidationException::withMessages(['username' => 'Este nombre de usuario ya está en uso.']);
                }
                $uuid = (string) Str::uuid();
                $id = DB::table('users')->insertGetId(['uuid' => $uuid, 'name' => $name, 'email' => null, 'username' => $username, 'password' => Hash::make($password), 'status' => 'disabled', 'created_at' => now(), 'updated_at' => now()]);
                $membership = DB::table('school_memberships')->insertGetId(['school_id' => $schoolId, 'user_id' => $id, 'status' => 'invited', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'guardian', 'granted_by_user_id' => $actorId, 'granted_at' => now()]);
                app(CatalogAudit::class)->record('guardian.account_provisioning_started', $actorId, $schoolId, 'user', $uuid, [$sourceField => $preKey], ipAddress: $ip);

                return $uuid;
            });
        } catch (QueryException $e) {
            if (DB::table('users')->whereRaw('LOWER(username) = ?', [$username])->exists()) {
                throw ValidationException::withMessages(['username' => 'Este nombre de usuario ya está en uso.']);
            }
            throw $e;
        }
    }

    private function activate(int $schoolId, string $uuid, int $actorId, ?string $ip): void
    {
        DB::transaction(function () use ($schoolId, $uuid, $actorId, $ip): void {
            $user = DB::table('users')->where('uuid', $uuid)->where('status', 'disabled')->lockForUpdate()->first();
            $member = $user ? DB::table('school_memberships')->where('user_id', $user->id)->where('school_id', $schoolId)->where('status', 'invited')->lockForUpdate()->first() : null;
            if (! $member) {
                throw ValidationException::withMessages(['account' => 'La cuenta pendiente requiere conciliación.']);
            }
            DB::table('school_memberships')->where('id', $member->id)->update(['status' => 'active', 'joined_at' => now(), 'updated_at' => now()]);
            DB::table('users')->where('id', $user->id)->update(['status' => 'active', 'updated_at' => now()]);
            app(CatalogAudit::class)->record('guardian.account_provisioning_completed', $actorId, $schoolId, 'user', $uuid, [], ipAddress: $ip);
        });
    }
}
