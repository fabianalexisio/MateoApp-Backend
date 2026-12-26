<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/** Matrículas vigentes y vínculos explícitos de sus apoderados principales. */
final class EnrollmentGuardianAccounts
{
    /** La matrícula y el contacto se comprueban de nuevo antes de cada operación. */
    public function primary(ConnectionInterface $db, string $year, string $key, string $today, bool $lock = false): object
    {
        if ($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures')
            && $db->table('gestion_pre_enrollment_annual_closures')->where('source_year_key', $year)->where('status', 'closed')->exists()) {
            throw ValidationException::withMessages(['academic_year_key' => 'El acceso de apoderados de ese año fue conciliado en el cierre anual.']);
        }
        $query = $db->table('gestion_enrollments')->where('enrollment_key', $key)
            ->where('academic_year_key', $year)->whereIn('status', ['active', 'enrolled']);
        $enrollment = ($lock ? $query->lockForUpdate() : $query)->first();
        if (! $enrollment) {
            throw ValidationException::withMessages(['enrollment' => 'La matrícula ya no está vigente.']);
        }
        $query = $db->table('gestion_student_guardians as sg')
            ->join('gestion_guardians as g', 'g.guardian_key', '=', 'sg.guardian_key')
            ->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')
            ->where('sg.student_key', $enrollment->student_key)->where('sg.is_primary_contact', true)
            ->where('sg.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('sg.effective_until')->orWhere('sg.effective_until', '>=', $today));
        $contacts = ($lock ? $query->lockForUpdate() : $query)->get(['g.guardian_key', 'p.person_key', 'p.given_names', 'p.document_type', 'p.document_number']);
        if ($contacts->count() !== 1) {
            throw ValidationException::withMessages(['guardian' => 'El contacto principal requiere revisión en la matrícula.']);
        }

        return $contacts->first();
    }

    public function verifiedAccount(ConnectionInterface $db, string $guardianKey, bool $lock = false): ?object
    {
        $query = $db->table('gestion_guardian_account_links')->where('guardian_key', $guardianKey)
            ->where('status', 'active')->whereNull('revoked_at');
        $links = ($lock ? $query->lockForUpdate() : $query)->get(['guardian_account_link_key', 'platform_user_uuid']);
        if ($links->count() > 1) {
            throw ValidationException::withMessages(['guardian' => 'Hay varias cuentas vinculadas; se requiere conciliación.']);
        }

        return $links->first();
    }

    public function candidates(ConnectionInterface $db, string $year, string $today): array
    {
        if (! $db->table('gestion_academic_years')->where('academic_year_key', $year)->exists()) {
            throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar del colegio.']);
        }
        $enrollments = $db->table('gestion_enrollments as e')
            ->join('gestion_students as s', 's.student_key', '=', 'e.student_key')
            ->join('gestion_people as p', 'p.person_key', '=', 's.person_key')
            ->leftJoin('gestion_enrollment_profiles as profile', 'profile.enrollment_key', '=', 'e.enrollment_key')
            ->where('e.academic_year_key', $year)->whereIn('e.status', ['active', 'enrolled'])
            ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                ->whereColumn('closure.source_year_key', 'e.academic_year_key')->where('closure.status', 'closed')))
            ->orderBy('e.enrollment_key')->limit(5001)
            ->get(['e.enrollment_key', 'e.student_key', 'e.course_key', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname', 'p.document_number', 'profile.declared_sex']);
        if ($enrollments->count() > 5000) {
            throw ValidationException::withMessages(['academic_year_key' => 'El año supera el límite de revisión disponible.']);
        }
        $contacts = $db->table('gestion_student_guardians as sg')
            ->join('gestion_guardians as g', 'g.guardian_key', '=', 'sg.guardian_key')
            ->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')
            ->whereIn('sg.student_key', $enrollments->pluck('student_key')->all())
            ->where('sg.is_primary_contact', true)->where('sg.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('sg.effective_until')->orWhere('sg.effective_until', '>=', $today))
            ->get(['sg.student_key', 'g.guardian_key', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname', 'p.document_type', 'p.document_number'])
            ->groupBy('student_key');
        $guardianKeys = $contacts->flatten(1)->pluck('guardian_key')->unique()->values()->all();
        $accounts = $db->table('gestion_guardian_account_links')->whereIn('guardian_key', $guardianKeys)
            ->where('status', 'active')->whereNull('revoked_at')
            ->get(['guardian_key', 'guardian_account_link_key', 'platform_user_uuid'])->groupBy('guardian_key');
        $accessAvailable = $db->getSchemaBuilder()->hasTable('gestion_student_guardian_access');
        $blocked = $accessAvailable ? $db->table('gestion_student_guardian_access')->where('status', 'blocked')
            ->whereIn('student_key', $enrollments->pluck('student_key')->all())->get(['student_key', 'platform_user_uuid'])
            ->mapWithKeys(fn ($row) => [$row->student_key.':'.$row->platform_user_uuid => true])->all() : [];
        $rows = [];
        foreach ($enrollments as $enrollment) {
            $primary = $contacts->get($enrollment->student_key, collect());
            $guardian = $primary->count() === 1 ? $primary->first() : null;
            $links = $guardian ? $accounts->get($guardian->guardian_key, collect()) : collect();
            $accountUuid = $links->count() === 1 ? $links->first()->platform_user_uuid : null;
            $isBlocked = $accountUuid && isset($blocked[$enrollment->student_key.':'.$accountUuid]);
            $rows[] = [
                'enrollment_key' => $enrollment->enrollment_key, 'student_key' => $enrollment->student_key, 'course_key' => $enrollment->course_key,
                'student_name' => trim(implode(' ', array_filter([$enrollment->given_names, $enrollment->paternal_surname, $enrollment->maternal_surname]))),
                'given_names' => $enrollment->given_names, 'paternal_surname' => $enrollment->paternal_surname,
                'maternal_surname' => $enrollment->maternal_surname, 'document_number' => $enrollment->document_number,
                'declared_sex' => $enrollment->declared_sex,
                'guardian_name' => $guardian ? trim(implode(' ', array_filter([$guardian->given_names, $guardian->paternal_surname, $guardian->maternal_surname]))) : '',
                'guardian_document' => $guardian->document_number ?? '',
                'account_uuid' => $accountUuid,
                'access_management_available' => $accessAvailable,
                'account_status' => $primary->count() !== 1 || $links->count() > 1 ? 'review' : ($accountUuid && ! $isBlocked ? 'linked' : 'unlinked'),
            ];
        }

        return $rows;
    }
}
