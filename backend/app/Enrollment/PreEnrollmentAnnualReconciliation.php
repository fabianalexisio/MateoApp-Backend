<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Revisión de cierre: no cambia matrículas, vínculos ni cuentas. */
final class PreEnrollmentAnnualReconciliation
{
    public static function assertOpen(ConnectionInterface $db, string $year): void
    {
        if ($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures')
            && $db->table('gestion_pre_enrollment_annual_closures')->where('destination_year_key', $year)->where('status', 'closed')->exists()) {
            throw ValidationException::withMessages(['academic_year_key' => 'La prematrícula está cerrada; debe reabrirse para modificarla.']);
        }
    }

    public function close(ConnectionInterface $db, int $schoolId, string $schoolUuid, string $sourceYear, string $destinationYear, string $today, string $fingerprint, string $actor, ?string $ip): array
    {
        return $db->transaction(function () use ($db, $schoolId, $schoolUuid, $sourceYear, $destinationYear, $today, $fingerprint, $actor, $ip): array {
            if (! $db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures')) {
                throw ValidationException::withMessages(['school' => 'La gestión requiere la migración de cierre anual.']);
            }
            $installation = $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
            if (! $installation || ! hash_equals($schoolUuid, (string) $installation->school_uuid)) {
                throw ValidationException::withMessages(['school' => 'La instalación no corresponde al colegio.']);
            }
            // Los otros años pueden mantener acceso de hermanos: evitar que una
            // matrícula o prematrícula cambie mientras se revisa el efecto.
            $db->table('gestion_academic_years')->orderBy('academic_year_key')->lockForUpdate()->get(['academic_year_key']);
            $existing = $db->table('gestion_pre_enrollment_annual_closures')->where('destination_year_key', $destinationYear)->lockForUpdate()->first();
            if ($existing && ($existing->status === 'closed' || $existing->source_year_key !== $sourceYear)) {
                throw ValidationException::withMessages(['academic_year' => 'El proceso ya está cerrado o su año de origen no coincide.']);
            }
            $enrollments = $db->table('gestion_enrollments')->whereIn('academic_year_key', [$sourceYear, $destinationYear])->orderBy('enrollment_key')->lockForUpdate()->get(['enrollment_key', 'student_key']);
            $preRows = $db->table('gestion_pre_enrollments')->where('academic_year_key', $destinationYear)->orderBy('pre_enrollment_key')->lockForUpdate()->get(['pre_enrollment_key', 'student_key']);
            $pres = $preRows->pluck('pre_enrollment_key')->all();
            $studentKeys = $enrollments->pluck('student_key')->merge($preRows->pluck('student_key'))->filter()->unique()->sort()->values()->all();
            $guardianLinks = $db->table('gestion_student_guardians')->whereIn('student_key', $studentKeys)->orderBy('student_guardian_key')->lockForUpdate()->get(['guardian_key']);
            $accountLinks = $db->table('gestion_guardian_account_links')->whereIn('guardian_key', $guardianLinks->pluck('guardian_key')->unique()->all())->orderBy('guardian_account_link_key')->lockForUpdate()->get(['guardian_account_link_key', 'platform_user_uuid']);
            $accountLinks = $db->table('gestion_guardian_account_links')->whereIn('platform_user_uuid', $accountLinks->pluck('platform_user_uuid')->unique()->all())->orderBy('guardian_account_link_key')->lockForUpdate()->get(['guardian_account_link_key', 'guardian_key']);
            $db->table('gestion_student_guardians')->whereIn('guardian_key', $accountLinks->pluck('guardian_key')->unique()->all())->orderBy('student_guardian_key')->lockForUpdate()->get(['student_guardian_key']);
            $db->table('gestion_pre_guardian_links')->where(fn ($q) => $q->whereIn('pre_enrollment_key', $pres)->orWhere(fn ($other) => $other->whereIn('guardian_account_link_key', $accountLinks->pluck('guardian_account_link_key')->all())))
                ->orderBy('pre_guardian_link_key')->lockForUpdate()->get(['pre_guardian_link_key']);
            $members = DB::table('school_memberships')->where('school_id', $schoolId)->orderBy('id')->lockForUpdate()->get(['id', 'user_id']);
            DB::table('school_membership_roles')->whereIn('membership_id', $members->pluck('id'))->orderBy('membership_id')->lockForUpdate()->get(['membership_id']);
            DB::table('users')->whereIn('id', $members->pluck('user_id'))->orderBy('id')->lockForUpdate()->get(['id']);
            $preview = $this->preview($db, $schoolId, $schoolUuid, $sourceYear, $destinationYear, $today);
            if (! $preview['can_close']) {
                throw ValidationException::withMessages(['records' => 'Hay estudiantes, fichas o cuentas pendientes de revisión; no se cerró el proceso.']);
            }
            if (! hash_equals($preview['fingerprint'], $fingerprint)) {
                throw ValidationException::withMessages(['records' => 'La información cambió; vuelve a revisar el cierre.']);
            }
            $now = now();
            $db->table('gestion_pre_enrollment_annual_closures')->updateOrInsert(['destination_year_key' => $destinationYear], [
                'source_year_key' => $sourceYear, 'status' => 'closed', 'closed_by_platform_user_uuid' => $actor,
                'closed_at' => $now, 'reopened_by_platform_user_uuid' => null, 'reopened_at' => null,
            ]);
            $db->table('gestion_pre_enrollment_family_access')->updateOrInsert(['academic_year_key' => $destinationYear],
                ['is_enabled' => false, 'updated_by_platform_user_uuid' => $actor, 'updated_at' => $now]);
            $this->audit($db, $actor, $destinationYear, $sourceYear, 'pre_enrollment.annual_closed', $ip);

            return ['closed' => true];
        });
    }

    public function reopen(ConnectionInterface $db, string $schoolUuid, string $sourceYear, string $destinationYear, string $actor, ?string $ip): array
    {
        return $db->transaction(function () use ($db, $schoolUuid, $sourceYear, $destinationYear, $actor, $ip): array {
            if (! $db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures')) {
                throw ValidationException::withMessages(['school' => 'La gestión requiere la migración de cierre anual.']);
            }
            $installation = $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
            if (! $installation || ! hash_equals($schoolUuid, (string) $installation->school_uuid)) {
                throw ValidationException::withMessages(['school' => 'La instalación no corresponde al colegio.']);
            }
            $db->table('gestion_academic_years')->whereIn('academic_year_key', [$sourceYear, $destinationYear])->orderBy('academic_year_key')->lockForUpdate()->get();
            $closure = $db->table('gestion_pre_enrollment_annual_closures')->where('destination_year_key', $destinationYear)->lockForUpdate()->first();
            if (! $closure || $closure->status !== 'closed' || $closure->source_year_key !== $sourceYear) {
                throw ValidationException::withMessages(['academic_year' => 'No existe un cierre de esos años para reabrir.']);
            }
            $db->table('gestion_pre_enrollment_annual_closures')->where('destination_year_key', $destinationYear)
                ->update(['status' => 'reopened', 'reopened_by_platform_user_uuid' => $actor, 'reopened_at' => now()]);
            $this->audit($db, $actor, $destinationYear, $sourceYear, 'pre_enrollment.annual_reopened', $ip);

            return ['reopened' => true];
        });
    }

    private function audit(ConnectionInterface $db, string $actor, string $destination, string $source, string $action, ?string $ip): void
    {
        $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor,
            'actor_staff_key' => null, 'action' => $action, 'target_type' => 'academic_year', 'target_key' => $destination,
            'metadata_json' => json_encode(['source_year_key' => $source], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => now()]);
    }

    /** Calcula el efecto en el colegio, conservando otros años, hijos y roles. */
    private function affectedAccounts(ConnectionInterface $db, int $schoolId, string $sourceYear, string $destinationYear, string $today, bool $closuresAvailable): array
    {
        $accounts = $db->table('gestion_enrollments as e')->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'e.academic_year_key')
            ->join('gestion_student_guardians as g', 'g.student_key', '=', 'e.student_key')
            ->join('gestion_guardian_account_links as a', 'a.guardian_key', '=', 'g.guardian_key')
            ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'g.guardian_key')
            ->join('gestion_people as p', 'p.person_key', '=', 'guardian.person_key')
            ->where('e.academic_year_key', $sourceYear)->whereIn('e.status', ['active', 'enrolled'])->whereIn('year.status', ['active', 'preparation'])
            ->where(fn ($q) => StudentGuardianAccess::excludeBlocked($q, $db, 'e.student_key', 'a.platform_user_uuid'))
            ->where('g.effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('g.effective_until')->orWhere('g.effective_until', '>=', $today))
            ->where('a.status', 'active')->whereNull('a.revoked_at')->orderBy('a.platform_user_uuid')->orderBy('g.guardian_key')->orderBy('g.student_guardian_key')->limit(5001)
            ->get(['a.platform_user_uuid', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname']);
        if ($accounts->count() > 5000) throw ValidationException::withMessages(['records' => 'El año supera el límite de cuentas revisables.']);
        $accounts = $accounts->unique('platform_user_uuid')->keyBy('platform_user_uuid');
        $uuids = $accounts->keys()->all();
        if ($uuids === []) return [];
        $members = DB::table('school_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('school_membership_roles as role', 'role.membership_id', '=', 'm.id')
            ->where('m.school_id', $schoolId)->where('m.status', 'active')->where('u.status', 'active')
            ->whereIn('u.uuid', $uuids)->get(['u.uuid', 'role.role_key'])->groupBy('uuid');
        $remainingEnrollments = $db->table('gestion_guardian_account_links as a')
            ->join('gestion_student_guardians as g', 'g.guardian_key', '=', 'a.guardian_key')
            ->join('gestion_enrollments as e', 'e.student_key', '=', 'g.student_key')
            ->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'e.academic_year_key')
            ->whereIn('a.platform_user_uuid', $uuids)->where('a.status', 'active')->whereNull('a.revoked_at')
            ->where('g.effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('g.effective_until')->orWhere('g.effective_until', '>=', $today))
            ->where('e.academic_year_key', '!=', $sourceYear)->whereIn('e.status', ['active', 'enrolled'])->whereIn('y.status', ['active', 'preparation'])
            ->where(fn ($q) => StudentGuardianAccess::excludeBlocked($q, $db, 'e.student_key', 'a.platform_user_uuid'))
            ->when($closuresAvailable, fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                ->whereColumn('closure.source_year_key', 'e.academic_year_key')->where('closure.status', 'closed')))
            ->distinct()->pluck('a.platform_user_uuid')->all();
        $remainingPre = $db->table('gestion_guardian_account_links as a')->join('gestion_pre_guardian_links as l', 'l.guardian_account_link_key', '=', 'a.guardian_account_link_key')
            ->join('gestion_pre_enrollments as p', 'p.pre_enrollment_key', '=', 'l.pre_enrollment_key')
            ->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'p.academic_year_key')
            ->whereIn('a.platform_user_uuid', $uuids)->where('a.status', 'active')->whereNull('a.revoked_at')->where('l.status', 'active')->whereNull('l.revoked_at')
            ->whereNotIn('p.academic_year_key', [$sourceYear, $destinationYear])->whereIn('p.status', ['pending', 'in_review'])->whereIn('y.status', ['active', 'preparation'])
            ->where(fn ($q) => StudentGuardianAccess::excludeBlocked($q, $db, 'p.student_key', 'a.platform_user_uuid'))
            ->whereRaw('l.revision_number = (SELECT MAX(r.revision_number) FROM gestion_pre_enrollment_revisions r WHERE r.pre_enrollment_key = p.pre_enrollment_key)')
            ->where(function ($q): void {
                $q->whereNotExists(fn ($w) => $w->selectRaw('1')->from('gestion_enrollments as w')->whereColumn('w.student_key', 'p.student_key')->whereColumn('w.academic_year_key', 'p.academic_year_key')->where('w.status', 'withdrawn'))
                    ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('gestion_enrollments as active')->whereColumn('active.student_key', 'p.student_key')->whereColumn('active.academic_year_key', 'p.academic_year_key')->whereIn('active.status', ['active', 'enrolled']));
            })->when($closuresAvailable, fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')->where('closure.status', 'closed')
                ->where(fn ($years) => $years->whereColumn('closure.source_year_key', 'p.academic_year_key')->orWhere(fn ($other) => $other->whereColumn('closure.destination_year_key', 'p.academic_year_key')))))
            ->distinct()->pluck('a.platform_user_uuid')->all();
        $remaining = array_fill_keys(array_merge($remainingEnrollments, $remainingPre), true);
        $affected = [];
        foreach ($accounts as $uuid => $person) {
            $roles = ($members->get($uuid) ?? collect())->pluck('role_key')->all();
            if (! in_array('guardian', $roles, true) || isset($remaining[$uuid])) continue;
            $affected[] = ['account_uuid' => $uuid, 'name' => trim(implode(' ', array_filter([$person->given_names, $person->paternal_surname, $person->maternal_surname]))),
                'other_roles_preserved' => count(array_diff($roles, ['guardian'])) > 0];
        }

        return $affected;
    }

    public function preview(ConnectionInterface $db, int $schoolId, string $schoolUuid, string $sourceYear, string $destinationYear, string $today): array
    {
        $years = $db->table('gestion_academic_years')->whereIn('academic_year_key', [$sourceYear, $destinationYear])->get()->keyBy('academic_year_key');
        $source = $years->get($sourceYear);
        $destination = $years->get($destinationYear);
        if (! $source || ! $destination || $source->establishment_key !== $destination->establishment_key || (int) $destination->year_number !== (int) $source->year_number + 1
            || ! in_array($destination->status, ['preparation', 'active'], true)) {
            throw ValidationException::withMessages(['academic_year' => 'Selecciona años consecutivos del mismo establecimiento y un destino abierto.']);
        }
        $sourceRows = $db->table('gestion_enrollments as e')
            ->join('gestion_students as s', 's.student_key', '=', 'e.student_key')
            ->join('gestion_people as p', 'p.person_key', '=', 's.person_key')
            ->leftJoin('gestion_courses as c', 'c.course_key', '=', 'e.course_key')
            ->where('e.academic_year_key', $sourceYear)->whereIn('e.status', ['active', 'enrolled'])
            ->orderBy('e.enrollment_key')->limit(5001)
            ->get(['e.student_key', 'e.enrollment_key', 'c.name as course_name', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname']);
        if ($sourceRows->count() > 5000) {
            throw ValidationException::withMessages(['records' => 'El año supera el límite de revisión disponible.']);
        }
        $pres = $db->table('gestion_pre_enrollments')->where('academic_year_key', $destinationYear)
            ->orderBy('pre_enrollment_key')->limit(5001)
            ->get(['pre_enrollment_key', 'student_key', 'course_key', 'status', 'formalized_enrollment_key']);
        if ($pres->count() > 5000) {
            throw ValidationException::withMessages(['records' => 'El destino supera el límite de revisión disponible.']);
        }
        $sourcePending = $db->table('gestion_pre_enrollments')->where('academic_year_key', $sourceYear)
            ->whereIn('status', ['pending', 'in_review'])->orderBy('pre_enrollment_key')->limit(5001)
            ->get(['pre_enrollment_key', 'student_key', 'course_key']);
        if ($sourcePending->count() > 5000) {
            throw ValidationException::withMessages(['records' => 'El origen supera el límite de fichas revisables.']);
        }
        $enrollments = $db->table('gestion_enrollments as e')->join('gestion_students as s', 's.student_key', '=', 'e.student_key')
            ->join('gestion_people as p', 'p.person_key', '=', 's.person_key')->where('e.academic_year_key', $destinationYear)
            ->orderBy('e.enrollment_key')->limit(5001)->get(['e.enrollment_key', 'e.student_key', 'e.status', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname']);
        if ($enrollments->count() > 5000) {
            throw ValidationException::withMessages(['records' => 'El destino supera el límite de revisión disponible.']);
        }
        $byPre = $pres->whereNotNull('student_key')->groupBy('student_key');
        $byEnrollment = $enrollments->groupBy('student_key');
        $sourceCounts = $sourceRows->groupBy('student_key');
        $rows = [];
        foreach ($sourceRows as $row) {
            $pre = $byPre->get($row->student_key, collect());
            $target = $byEnrollment->get($row->student_key, collect());
            $active = $target->whereIn('status', ['active', 'enrolled']);
            $status = match (true) {
                $sourceCounts->get($row->student_key)->count() !== 1 || $pre->count() > 1 || $active->count() > 1 => 'review',
                $pre->count() === 1 && $pre->first()->status === 'not_continuing' && $active->isNotEmpty() => 'review',
                $pre->count() === 1 && in_array($pre->first()->status, ['pending', 'in_review'], true) => 'pending',
                $pre->count() === 1 && $pre->first()->status === 'formalized' && ($active->count() !== 1 || $active->first()->enrollment_key !== $pre->first()->formalized_enrollment_key) => 'review',
                $active->count() === 1 => 'enrolled',
                $pre->count() === 1 && $pre->first()->status === 'not_continuing' => 'not_continuing',
                $pre->isNotEmpty() || $target->isNotEmpty() => 'review',
                default => 'undecided',
            };
            $rows[] = ['student_key' => $row->student_key, 'name' => trim(implode(' ', array_filter([$row->given_names, $row->paternal_surname, $row->maternal_surname]))),
                'course_name' => $row->course_name, 'status' => $status];
        }
        $pending = $pres->whereIn('status', ['pending', 'in_review'])->count();
        $unlinked = $pres->whereNull('student_key')->count();
        $inconsistent = 0;
        $preIssues = [];
        foreach ($pres as $pre) {
            $active = $pre->student_key ? $byEnrollment->get($pre->student_key, collect())->whereIn('status', ['active', 'enrolled']) : collect();
            $bad = ($pre->status === 'formalized' && ($active->count() !== 1 || $active->first()->enrollment_key !== $pre->formalized_enrollment_key))
                || ($pre->status === 'not_continuing' && $active->isNotEmpty())
                || (! in_array($pre->status, ['pending', 'in_review', 'formalized', 'not_continuing'], true))
                || ($pre->status !== 'formalized' && $pre->formalized_enrollment_key !== null);
            if ($bad) {
                $inconsistent++;
            }
            if ($bad || $pre->student_key === null || in_array($pre->status, ['pending', 'in_review'], true)) {
                $preIssues[$pre->pre_enrollment_key] = ['pre_enrollment_key' => $pre->pre_enrollment_key, 'student_key' => $pre->student_key,
                    'course_key' => $pre->course_key, 'reason' => $bad ? 'inconsistent' : ($pre->student_key === null ? 'unlinked' : 'pending')];
            }
        }
        foreach ($sourcePending as $pre) {
            $preIssues[$pre->pre_enrollment_key] = ['pre_enrollment_key' => $pre->pre_enrollment_key, 'student_key' => $pre->student_key,
                'course_key' => $pre->course_key, 'reason' => 'source_pending'];
        }
        if ($preIssues !== []) {
            $revisions = $db->table('gestion_pre_enrollment_revisions as r')->whereIn('r.pre_enrollment_key', array_keys($preIssues))
                ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = r.pre_enrollment_key)')
                ->get(['r.pre_enrollment_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version'])->keyBy('pre_enrollment_key');
            $cipher = new PreEnrollmentCipher(config('pre-enrollment.keys', []));
            foreach ($preIssues as $key => &$issue) {
                $revision = $revisions->get($key);
                if (! $revision) throw ValidationException::withMessages(['records' => 'Una ficha no tiene revisión disponible; requiere conciliación.']);
                $payload = $cipher->decrypt($revision->payload_ciphertext, $revision->payload_sha256, $schoolUuid, $key, (int) $revision->revision_number, $revision->encryption_key_version);
                $issue['name'] = trim(implode(' ', array_filter([$payload['given_names'] ?? '', $payload['paternal_surname'] ?? '', $payload['maternal_surname'] ?? ''])));
            }
            unset($issue);
        }
        $duplicateGroups = $enrollments->whereIn('status', ['active', 'enrolled'])->groupBy('student_key')->filter(fn ($entries) => $entries->count() > 1);
        $duplicateDestinations = $duplicateGroups->count();
        $duplicateRecords = $duplicateGroups->map(function ($entries): array {
            $person = $entries->first();
            return ['student_key' => $person->student_key, 'name' => trim(implode(' ', array_filter([$person->given_names, $person->paternal_surname, $person->maternal_surname])))];
        })->values()->all();
        $accountIssues = [];
        $links = $db->table('gestion_pre_enrollments as p')
            ->join('gestion_pre_guardian_links as link', 'link.pre_enrollment_key', '=', 'p.pre_enrollment_key')
            ->leftJoin('gestion_guardian_account_links as a', 'a.guardian_account_link_key', '=', 'link.guardian_account_link_key')
            ->leftJoin('gestion_students as s', 's.student_key', '=', 'p.student_key')
            ->leftJoin('gestion_people as person', 'person.person_key', '=', 's.person_key')
            ->where('p.academic_year_key', $destinationYear)->where('p.status', 'formalized')
            ->where('link.status', 'active')->whereNull('link.revoked_at')->orderBy('p.pre_enrollment_key')->orderBy('link.pre_guardian_link_key')
            ->limit(5001)->get(['p.student_key', 'p.pre_enrollment_key', 'link.revision_number', 'a.guardian_key', 'a.platform_user_uuid', 'a.status as account_status', 'a.revoked_at',
                'person.given_names', 'person.paternal_surname', 'person.maternal_surname']);
        if ($links->count() > 5000) {
            throw ValidationException::withMessages(['records' => 'El destino supera el límite de vínculos revisables.']);
        }
        $linkCounts = $links->groupBy('pre_enrollment_key');
        foreach ($links as $link) {
            $currentRevision = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $link->pre_enrollment_key)->max('revision_number');
            $blocked = $db->getSchemaBuilder()->hasTable('gestion_student_guardian_access')
                && $db->table('gestion_student_guardian_access')->where('student_key', $link->student_key)
                    ->where('platform_user_uuid', $link->platform_user_uuid)->where('status', 'blocked')->exists();
            $matches = $link->student_key && $link->guardian_key && $link->account_status === 'active' && $link->revoked_at === null
                && ! $blocked
                && $linkCounts->get($link->pre_enrollment_key)->count() === 1
                && (int) $currentRevision === (int) $link->revision_number
                && $db->table('gestion_guardian_account_links')->where('guardian_key', $link->guardian_key)->where('status', 'active')->whereNull('revoked_at')->count() === 1
                && DB::table('school_memberships as m')->join('school_membership_roles as role', 'role.membership_id', '=', 'm.id')->join('users as u', 'u.id', '=', 'm.user_id')
                    ->where('m.school_id', $schoolId)->where('m.status', 'active')->where('role.role_key', 'guardian')->where('u.uuid', $link->platform_user_uuid)->where('u.status', 'active')->exists()
                && $db->table('gestion_student_guardians')->where('student_key', $link->student_key)->where('guardian_key', $link->guardian_key)
                    ->where('is_primary_contact', true)->where('effective_from', '<=', $today)
                    ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $today))->exists();
            if (! $matches) $accountIssues[] = ['student_key' => $link->student_key, 'pre_enrollment_key' => $link->pre_enrollment_key,
                'name' => trim(implode(' ', array_filter([$link->given_names, $link->paternal_surname, $link->maternal_surname])))];
        }
        $targetStudents = $enrollments->whereIn('status', ['active', 'enrolled'])->unique('student_key')->keyBy('student_key');
        $targetContacts = $db->table('gestion_student_guardians')->whereIn('student_key', $targetStudents->keys()->all())
            ->where('is_primary_contact', true)->where('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $today))
            ->get(['student_key', 'guardian_key'])->groupBy('student_key');
        $targetAccounts = $db->table('gestion_guardian_account_links')->whereIn('guardian_key', $targetContacts->flatten(1)->pluck('guardian_key')->unique()->all())
            ->where('status', 'active')->whereNull('revoked_at')->get(['guardian_key', 'platform_user_uuid'])->groupBy('guardian_key');
        $targetUuids = $targetAccounts->flatten(1)->pluck('platform_user_uuid')->unique()->all();
        $activeAccounts = DB::table('school_memberships as m')->join('school_membership_roles as role', 'role.membership_id', '=', 'm.id')
            ->join('users as u', 'u.id', '=', 'm.user_id')->where('m.school_id', $schoolId)->where('m.status', 'active')
            ->where('role.role_key', 'guardian')->where('u.status', 'active')->whereIn('u.uuid', $targetUuids)->pluck('u.uuid')->all();
        foreach ($targetStudents as $studentKey => $student) {
            $contacts = $targetContacts->get($studentKey, collect());
            $accounts = $contacts->count() === 1 ? $targetAccounts->get($contacts->first()->guardian_key, collect()) : collect();
            $invalid = $contacts->count() !== 1 || $accounts->count() > 1
                || ($accounts->count() === 1 && ! in_array($accounts->first()->platform_user_uuid, $activeAccounts, true));
            if ($invalid) {
                $accountIssues[] = ['student_key' => $studentKey, 'pre_enrollment_key' => null,
                    'name' => trim(implode(' ', array_filter([$student->given_names, $student->paternal_surname, $student->maternal_surname])))];
            }
        }
        $accountIssues = collect($accountIssues)->unique(fn ($issue) => $issue['student_key'] ?: $issue['pre_enrollment_key'])->values()->all();
        $counts = collect($rows)->countBy('status');
        $blocking = $pending + $sourcePending->count() + $unlinked + $inconsistent + $duplicateDestinations + count($accountIssues) + (int) $counts->get('review', 0) + (int) $counts->get('undecided', 0);
        $available = $db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures');
        $closure = $available ? $db->table('gestion_pre_enrollment_annual_closures')->where('destination_year_key', $destinationYear)->first() : null;
        $affected = $this->affectedAccounts($db, $schoolId, $sourceYear, $destinationYear, $today, $available);
        $fingerprint = hash('sha256', json_encode(['source' => $sourceYear, 'destination' => $destinationYear, 'today' => $today,
            'source_rows' => $sourceRows->all(), 'source_pending' => $sourcePending->all(), 'fichas' => $pres->all(), 'enrollments' => $enrollments->all(),
            'links' => $links->all(), 'account_issues' => $accountIssues, 'affected_accounts' => $affected, 'closure' => $closure], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return ['source_year' => (int) $source->year_number, 'destination_year' => (int) $destination->year_number,
            'source_ends_on' => $source->ends_on, 'records' => $rows, 'pending_fichas' => $pending, 'source_pending_fichas' => $sourcePending->count(),
            'unlinked_fichas' => $unlinked, 'inconsistent_fichas' => $inconsistent, 'pre_review_records' => array_values($preIssues),
            'duplicate_destinations' => $duplicateDestinations, 'duplicate_destination_records' => $duplicateRecords, 'account_issues' => count($accountIssues), 'account_review_records' => $accountIssues,
            'counts' => ['enrolled' => (int) $counts->get('enrolled', 0), 'not_continuing' => (int) $counts->get('not_continuing', 0), 'pending' => (int) $counts->get('pending', 0), 'review' => (int) $counts->get('review', 0), 'undecided' => (int) $counts->get('undecided', 0)],
            'closure_available' => $available, 'closure_status' => $closure->status ?? null, 'affected_accounts' => $affected,
            'can_close' => $available && $blocking === 0 && ($closure->status ?? null) !== 'closed', 'fingerprint' => $fingerprint, 'writes_performed' => false];
    }
}
