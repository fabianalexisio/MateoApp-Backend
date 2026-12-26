<?php

namespace App\Enrollment;

use App\Rules\ChileanRut;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Gestiona relaciones explícitas, sin conceder acceso por sí mismas. */
final class PreEnrollmentGuardianLinks
{
    public function __construct(private readonly PreEnrollmentCipher $cipher) {}

    /** Resuelve únicamente una cuenta ya verificada en esta Gestión. */
    public function verifiedAccount(ConnectionInterface $db, string $school, string $year, string $preKey, int $revision, bool $allowMissing = false): ?string
    {
        return $this->verifiedAccountAndRun($db, $school, $year, $preKey, $revision, $allowMissing)['uuid'] ?? null;
    }

    /** Retorna el RUN de la ficha vigente junto a la cuenta verificada. */
    public function verifiedAccountAndRun(ConnectionInterface $db, string $school, string $year, string $preKey, int $revision, bool $allowMissing = false): ?array
    {
        $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $preKey)->where('academic_year_key', $year)->first();
        $snapshot = $pre && $pre->status !== 'not_continuing'
            ? $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $preKey)->orderByDesc('revision_number')->first()
            : null;
        if (! $snapshot || (int) $snapshot->revision_number !== $revision) {
            throw ValidationException::withMessages(['revision_number' => 'La ficha no está disponible o cambió; vuelve a cargarla.']);
        }
        $payload = $this->cipher->decrypt($snapshot->payload_ciphertext, $snapshot->payload_sha256, $school, $preKey, $revision, $snapshot->encryption_key_version);
        $primary = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
        $run = trim((string) ($primary[0]['document_number'] ?? ''));
        $provisional = $db->table('gestion_pre_guardian_links as l')
            ->join('gestion_guardian_account_links as a', 'a.guardian_account_link_key', '=', 'l.guardian_account_link_key')
            ->join('gestion_guardians as g', 'g.guardian_key', '=', 'a.guardian_key')
            ->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')
            ->where('l.pre_enrollment_key', $preKey)->where('l.revision_number', $revision)->where('l.status', 'active')
            ->where('a.status', 'active')->whereNull('a.revoked_at')->whereNull('p.document_number')
            ->get(['a.platform_user_uuid']);
        if ($provisional->count() === 1) {
            return ['uuid' => $provisional->first()->platform_user_uuid, 'run' => ''];
        }
        if ($provisional->count() > 1) {
            throw ValidationException::withMessages(['account' => 'Hay vínculos duplicados que requieren revisión.']);
        }
        if (count($primary) !== 1 || Validator::make(['run' => $run], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails()) {
            $linked = $db->table('gestion_pre_guardian_links as l')
                ->join('gestion_guardian_account_links as a', 'a.guardian_account_link_key', '=', 'l.guardian_account_link_key')
                ->where('l.pre_enrollment_key', $preKey)->where('l.revision_number', $revision)->where('l.status', 'active')
                ->where('a.status', 'active')->whereNull('a.revoked_at')->get(['a.platform_user_uuid']);
            if ($linked->count() === 1) {
                return ['uuid' => $linked->first()->platform_user_uuid, 'run' => ''];
            }
            if ($linked->isEmpty() && $allowMissing && count($primary) <= 1) {
                return null;
            }
            throw ValidationException::withMessages(['guardian' => 'El apoderado principal requiere un RUN válido.']);
        }
        $normalize = static fn ($value): string => ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', (string) $value)), '0');
        $accounts = $db->table('gestion_guardian_account_links as a')
            ->join('gestion_guardians as g', 'g.guardian_key', '=', 'a.guardian_key')
            ->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')
            ->where('a.status', 'active')->whereNull('a.revoked_at')->where('p.document_type', 'rut')
            ->get(['a.platform_user_uuid', 'p.document_number'])
            ->filter(fn ($account) => $normalize($account->document_number) === $normalize($run));
        if ($accounts->isEmpty() && $allowMissing) {
            return null;
        }
        if ($accounts->count() !== 1) {
            throw ValidationException::withMessages(['account' => 'No existe una única cuenta verificada para este apoderado en el colegio.']);
        }

        return ['uuid' => $accounts->first()->platform_user_uuid, 'run' => $run];
    }

    public function link(ConnectionInterface $db, string $school, string $year, string $preKey, int $revision, string $accountUuid, string $actor, ?string $ip): void
    {
        $db->transaction(function () use ($db, $school, $year, $preKey, $revision, $accountUuid, $actor, $ip): void {
            $db->table('gestion_academic_years')->where('academic_year_key', $year)->lockForUpdate()->first();
            PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $preKey)->where('academic_year_key', $year)->lockForUpdate()->first();
            if (! $pre || $pre->status === 'not_continuing') {
                throw ValidationException::withMessages(['pre_enrollment' => 'La prematrícula no está disponible.']);
            }
            $snapshot = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $preKey)->orderByDesc('revision_number')->first();
            if (! $snapshot || (int) $snapshot->revision_number !== $revision) {
                throw ValidationException::withMessages(['revision_number' => 'La ficha cambió; vuelve a cargarla.']);
            }
            $payload = $this->cipher->decrypt($snapshot->payload_ciphertext, $snapshot->payload_sha256, $school, $preKey, $revision, $snapshot->encryption_key_version);
            $primary = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
            $run = trim((string) ($primary[0]['document_number'] ?? ''));
            if (count($primary) !== 1 || Validator::make(['run' => $run], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails()) {
                throw ValidationException::withMessages(['guardian' => 'El apoderado principal requiere un RUN válido.']);
            }
            $account = $db->table('gestion_guardian_account_links as a')
                ->join('gestion_guardians as g', 'g.guardian_key', '=', 'a.guardian_key')
                ->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')
                ->where('a.platform_user_uuid', $accountUuid)->where('a.status', 'active')->whereNull('a.revoked_at')
                ->lockForUpdate()->get(['a.guardian_account_link_key', 'p.document_type', 'p.document_number']);
            $normalize = static fn ($value): string => ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', (string) $value)), '0');
            if ($account->count() !== 1 || $account[0]->document_type !== 'rut' || $normalize($account[0]->document_number) !== $normalize($run)) {
                throw ValidationException::withMessages(['account' => 'La cuenta no corresponde al apoderado principal verificado.']);
            }
            $active = $db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $preKey)->where('status', 'active')->lockForUpdate()->first();
            if ($active) {
                if ($active->guardian_account_link_key === $account[0]->guardian_account_link_key && (int) $active->revision_number === $revision) {
                    return;
                }
                throw ValidationException::withMessages(['guardian' => 'Ya existe un vínculo activo; desvincúlalo antes de cambiarlo.']);
            }
            $now = now();
            $key = (string) Str::ulid();
            $db->table('gestion_pre_guardian_links')->insert(['pre_guardian_link_key' => $key, 'pre_enrollment_key' => $preKey, 'revision_number' => $revision, 'guardian_account_link_key' => $account[0]->guardian_account_link_key, 'status' => 'active', 'linked_by_platform_user_uuid' => $actor, 'linked_at' => $now]);
            $this->audit($db, $actor, $ip, $key, 'pre_enrollment.guardian_linked', $now);
        });
    }

    public function unlink(ConnectionInterface $db, string $year, string $preKey, string $linkKey, string $actor, ?string $ip): void
    {
        $db->transaction(function () use ($db, $year, $preKey, $linkKey, $actor, $ip): void {
            $db->table('gestion_academic_years')->where('academic_year_key', $year)->lockForUpdate()->first();
            PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $preKey)->where('academic_year_key', $year)->lockForUpdate()->first();
            $link = $pre ? $db->table('gestion_pre_guardian_links')->where('pre_guardian_link_key', $linkKey)->where('pre_enrollment_key', $preKey)->where('status', 'active')->lockForUpdate()->first() : null;
            if (! $link) {
                throw ValidationException::withMessages(['guardian' => 'El vínculo ya no está disponible.']);
            }
            $now = now();
            $db->table('gestion_pre_guardian_links')->where('pre_guardian_link_key', $linkKey)->update(['status' => 'revoked', 'revoked_by_platform_user_uuid' => $actor, 'revoked_at' => $now]);
            $this->audit($db, $actor, $ip, $linkKey, 'pre_enrollment.guardian_unlinked', $now);
        });
    }

    private function audit(ConnectionInterface $db, string $actor, ?string $ip, string $key, string $action, mixed $now): void
    {
        $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => $action, 'target_type' => 'pre_guardian_link', 'target_key' => $key, 'metadata_json' => '{}', 'ip_address' => $ip, 'occurred_at' => $now]);
    }
}
