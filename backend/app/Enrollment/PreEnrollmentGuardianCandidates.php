<?php

namespace App\Enrollment;

use App\Rules\ChileanRut;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Propuestas de revisión, nunca vínculos autorizados. */
final class PreEnrollmentGuardianCandidates
{
    public function __construct(private readonly PreEnrollmentCipher $cipher) {}

    /** Registra únicamente que el colegio revisó la declaración importada. */
    public function review(ConnectionInterface $db, string $school, string $year, string $key, int $revision, string $document, string $actor, ?string $ip): void
    {
        $db->transaction(function () use ($db, $school, $year, $key, $revision, $document, $actor, $ip): void {
            $db->table('gestion_academic_years')->where('academic_year_key', $year)->lockForUpdate()->first();
            PreEnrollmentAnnualReconciliation::assertOpen($db, $year);
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->where('academic_year_key', $year)->lockForUpdate()->first();
            if (! $pre || $pre->status === 'not_continuing') {
                throw ValidationException::withMessages(['pre_enrollment_key' => 'La prematrícula no está disponible para revisión.']);
            }
            $snapshot = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $key)->orderByDesc('revision_number')->first();
            if (! $snapshot || (int) $snapshot->revision_number !== $revision) {
                throw ValidationException::withMessages(['revision_number' => 'La ficha cambió; vuelve a revisarla.']);
            }
            $payload = $this->cipher->decrypt($snapshot->payload_ciphertext, $snapshot->payload_sha256, $school, $key, $revision, $snapshot->encryption_key_version);
            $primary = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
            $run = trim((string) ($primary[0]['document_number'] ?? ''));
            $name = trim((string) ($primary[0]['given_names'] ?? ''));
            $normalize = static fn (string $value): string => ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', $value)), '0');
            if (count($primary) !== 1 || $name === '' || Validator::make(['run' => $run], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails() || $normalize($run) !== $normalize($document)) {
                throw ValidationException::withMessages(['document_number' => 'Los datos del apoderado no coinciden o requieren corrección.']);
            }
            if ($db->table('gestion_pre_guardian_reviews')->where('pre_enrollment_key', $key)->where('revision_number', $revision)->exists()) {
                return;
            }
            $now = now();
            $db->table('gestion_pre_guardian_reviews')->insert(['pre_enrollment_key' => $key, 'revision_number' => $revision, 'reviewed_by_platform_user_uuid' => $actor, 'reviewed_at' => $now]);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'pre_enrollment.guardian_reviewed', 'target_type' => 'pre_enrollment', 'target_key' => $key, 'metadata_json' => json_encode(['revision_number' => $revision], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => $now]);
        });
    }

    public function read(ConnectionInterface $db, string $school, string $year): array
    {
        if (! $db->table('gestion_academic_years')->where('academic_year_key', $year)->exists()) {
            throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar del colegio.']);
        }
        $rows = $db->table('gestion_pre_enrollments as p')
            ->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
            ->leftJoin('gestion_courses as c', 'c.course_key', '=', 'p.course_key')
            ->where('p.academic_year_key', $year)
            ->where('p.status', '!=', 'not_continuing')
            ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                ->whereColumn('closure.source_year_key', 'p.academic_year_key')->where('closure.status', 'closed')))
            ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($q) => $q->where(function ($pre): void {
                $pre->whereNotIn('p.status', ['pending', 'in_review'])->orWhere(fn ($alt) => $alt->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                    ->whereColumn('closure.destination_year_key', 'p.academic_year_key')->where('closure.status', 'closed')));
            }))
            ->where(function ($query): void {
                $query->where('p.status', '!=', 'formalized')
                    ->orWhereExists(function ($enrollment): void {
                        $enrollment->selectRaw('1')->from('gestion_enrollments as e')
                            ->whereColumn('e.student_key', 'p.student_key')
                            ->whereColumn('e.academic_year_key', 'p.academic_year_key')
                            ->whereIn('e.status', ['active', 'enrolled']);
                    });
            })
            ->where(function ($query): void {
                $query->whereNotExists(function ($withdrawn): void {
                    $withdrawn->selectRaw('1')->from('gestion_enrollments as w')
                        ->whereColumn('w.student_key', 'p.student_key')
                        ->whereColumn('w.academic_year_key', 'p.academic_year_key')->where('w.status', 'withdrawn');
                })->orWhereExists(function ($active): void {
                    $active->selectRaw('1')->from('gestion_enrollments as a')
                        ->whereColumn('a.student_key', 'p.student_key')
                        ->whereColumn('a.academic_year_key', 'p.academic_year_key')->whereIn('a.status', ['active', 'enrolled']);
                });
            })
            ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
            ->orderBy('p.pre_enrollment_key')->limit(5001)
            ->get(['p.pre_enrollment_key', 'p.student_key', 'p.status', 'p.course_key', 'c.name as course_name', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
        if ($rows->count() > 5000) {
            throw ValidationException::withMessages(['academic_year_key' => 'El año supera el límite de revisión disponible.']);
        }
        $reviews = $db->table('gestion_pre_guardian_reviews')->whereIn('pre_enrollment_key', $rows->pluck('pre_enrollment_key')->all())
            ->get(['pre_enrollment_key', 'revision_number'])->mapWithKeys(fn ($review) => [$review->pre_enrollment_key.':'.$review->revision_number => true]);
        $linksAvailable = $db->getSchemaBuilder()->hasTable('gestion_pre_guardian_links');
        $links = $linksAvailable
            ? $db->table('gestion_pre_guardian_links as link')
                ->leftJoin('gestion_guardian_account_links as account', function ($join): void {
                    $join->on('account.guardian_account_link_key', '=', 'link.guardian_account_link_key')
                        ->where('account.status', '=', 'active')->whereNull('account.revoked_at');
                })
                ->whereIn('link.pre_enrollment_key', $rows->pluck('pre_enrollment_key')->all())
                ->where('link.status', 'active')->whereNull('link.revoked_at')
                ->get(['link.pre_enrollment_key', 'link.pre_guardian_link_key', 'link.revision_number', 'account.platform_user_uuid'])->groupBy('pre_enrollment_key')
            : collect();

        $groups = [];
        $incomplete = [];
        foreach ($rows as $row) {
            $payload = $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $row->pre_enrollment_key, (int) $row->revision_number, $row->encryption_key_version);
            $primary = array_values(array_filter($payload['guardians'] ?? [], fn ($g) => is_array($g) && ($g['is_primary_contact'] ?? false) === true));
            $student = ['pre_enrollment_key' => $row->pre_enrollment_key, 'student_key' => $row->student_key, 'revision_number' => (int) $row->revision_number,
                'name' => trim(implode(' ', array_filter([$payload['given_names'] ?? '', $payload['paternal_surname'] ?? '', $payload['maternal_surname'] ?? '']))),
                'given_names' => (string) ($payload['given_names'] ?? ''),
                'paternal_surname' => (string) ($payload['paternal_surname'] ?? ''),
                'maternal_surname' => (string) ($payload['maternal_surname'] ?? ''),
                'document_number' => (string) ($payload['document_number'] ?? ''),
                'declared_sex' => (string) ($payload['profile']['declared_sex'] ?? ''),
                'course_key' => $row->course_key, 'course_name' => $row->course_name, 'status' => $row->status,
                'reviewed' => $reviews->has($row->pre_enrollment_key.':'.$row->revision_number)];
            $studentLinks = $links->get($row->pre_enrollment_key, collect());
            $student['guardian_link_status'] = ! $linksAvailable ? 'unavailable' : match (true) {
                $studentLinks->isEmpty() => 'unlinked',
                $studentLinks->count() !== 1 => 'inconsistent',
                (int) $studentLinks->first()->revision_number !== (int) $row->revision_number => 'outdated',
                default => 'linked',
            };
            $student['guardian_link_key'] = $studentLinks->count() === 1 ? $studentLinks->first()->pre_guardian_link_key : null;
            $student['guardian_account_uuid'] = $student['guardian_link_status'] === 'linked' ? $studentLinks->first()->platform_user_uuid : null;
            $guardian = count($primary) === 1 ? $primary[0] : [];
            $run = trim((string) ($guardian['document_number'] ?? ''));
            $name = trim((string) ($guardian['given_names'] ?? ''));
            $student['guardian_name'] = $name;
            if (count($primary) !== 1 || $name === '' || Validator::make(['run' => $run], ['run' => ['required', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]])->fails()) {
                $incomplete[] = ['student' => $student, 'declared_contacts' => array_map(static fn ($contact) => [
                    'name' => (string) ($contact['given_names'] ?? ''),
                    'document_number' => (string) ($contact['document_number'] ?? ''),
                ], $primary), 'reason' => 'Revisar nombre, RUN o contacto principal.'];

                continue;
            }
            $identity = ltrim(strtoupper((string) preg_replace('/[^0-9kK]/', '', $run)), '0');
            if (! isset($groups[$identity])) {
                $groups[$identity] = ['document_number' => $run, 'names' => [], 'students' => []];
            }
            if (! in_array($name, $groups[$identity]['names'], true)) {
                $groups[$identity]['names'][] = $name;
            }
            $groups[$identity]['students'][] = $student;
        }
        foreach ($groups as &$group) {
            $normalized = array_unique(array_map(fn ($name) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name))), $group['names']));
            $group['requires_review'] = count($normalized) > 1;
        }
        unset($group);

        return ['candidates' => array_values($groups), 'incomplete' => $incomplete, 'guardian_links_available' => $linksAvailable];
    }
}
