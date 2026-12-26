<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;

/** La membresía no sustituye la comprobación del vínculo escolar vigente. */
final class GuardianSchoolEligibility
{
    public function allows(ConnectionInterface $db, string $actor, string $today): bool
    {
        $closuresAvailable = $db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures');
        $enrolled = $db->table('gestion_guardian_account_links as account')
            ->join('gestion_student_guardians as link', 'link.guardian_key', '=', 'account.guardian_key')
            ->join('gestion_enrollments as e', 'e.student_key', '=', 'link.student_key')
            ->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'e.academic_year_key')
            ->where('account.platform_user_uuid', $actor)->where('account.status', 'active')->whereNull('account.revoked_at')
            ->where('link.effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today))
            ->whereIn('e.status', ['active', 'enrolled'])->whereIn('y.status', ['active', 'preparation'])
            ->where(fn ($q) => StudentGuardianAccess::excludeBlocked($q, $db, 'e.student_key', 'account.platform_user_uuid'))
            ->when($closuresAvailable, fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                ->whereColumn('closure.source_year_key', 'e.academic_year_key')->where('closure.status', 'closed')))->exists();
        if ($enrolled) {
            return true;
        }

        return $db->table('gestion_guardian_account_links as account')
            ->join('gestion_pre_guardian_links as link', 'link.guardian_account_link_key', '=', 'account.guardian_account_link_key')
            ->join('gestion_pre_enrollments as p', 'p.pre_enrollment_key', '=', 'link.pre_enrollment_key')
            ->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'p.academic_year_key')
            ->where('account.platform_user_uuid', $actor)->where('account.status', 'active')->whereNull('account.revoked_at')
            ->where('link.status', 'active')->whereNull('link.revoked_at')
            ->where(fn ($q) => StudentGuardianAccess::excludeBlocked($q, $db, 'p.student_key', 'account.platform_user_uuid'))
            ->whereIn('p.status', ['pending', 'in_review'])->whereIn('y.status', ['active', 'preparation'])
            ->when($closuresAvailable, fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                ->where('closure.status', 'closed')->where(fn ($years) => $years->whereColumn('closure.source_year_key', 'p.academic_year_key')->orWhere(fn ($q) => $q->whereColumn('closure.destination_year_key', 'p.academic_year_key')))))
            ->whereRaw('link.revision_number = (SELECT MAX(r.revision_number) FROM gestion_pre_enrollment_revisions r WHERE r.pre_enrollment_key = p.pre_enrollment_key)')
            ->where(function ($q): void {
                $q->whereNotExists(function ($w): void {
                    $w->selectRaw('1')->from('gestion_enrollments as w')->whereColumn('w.student_key', 'p.student_key')
                        ->whereColumn('w.academic_year_key', 'p.academic_year_key')->where('w.status', 'withdrawn');
                })->orWhereExists(function ($a): void {
                    $a->selectRaw('1')->from('gestion_enrollments as a')->whereColumn('a.student_key', 'p.student_key')
                        ->whereColumn('a.academic_year_key', 'p.academic_year_key')->whereIn('a.status', ['active', 'enrolled']);
                });
            })->exists();
    }
}
