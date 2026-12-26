<?php

namespace App\Documents;

use App\Enrollment\StudentGuardianAccess;
use Illuminate\Database\ConnectionInterface;

/** The caller must also authorize the school membership and the documents plugin. */
final class GuardianCertificateAccess
{
    public function student(ConnectionInterface $db, string $actor, string $student, string $today): bool
    {
        return $db->table('gestion_student_guardians as link')
            ->join('gestion_guardian_account_links as account', 'account.guardian_key', '=', 'link.guardian_key')
            ->where('link.student_key', $student)->where('account.platform_user_uuid', $actor)
            ->where(fn ($q) => StudentGuardianAccess::excludeBlocked($q, $db, 'link.student_key', 'account.platform_user_uuid'))
            ->where('account.status', 'active')->whereNull('account.revoked_at')
            ->where('link.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today))
            ->whereExists(function ($q) use ($db): void {
                $q->selectRaw('1')->from('gestion_enrollments as e')->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'e.academic_year_key')
                    ->whereColumn('e.student_key', 'link.student_key')->whereIn('e.status', ['active', 'enrolled'])->whereIn('y.status', ['active', 'preparation'])
                    ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($e) => $e->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                        ->whereColumn('closure.source_year_key', 'e.academic_year_key')->where('closure.status', 'closed')));
            })
            ->exists();
    }

    public function preEnrollment(ConnectionInterface $db, string $actor, string $preEnrollment): bool
    {
        return $db->table('gestion_pre_enrollments as p')
            ->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
            ->join('gestion_pre_guardian_links as link', function ($join): void {
                $join->on('link.pre_enrollment_key', '=', 'p.pre_enrollment_key')
                    ->on('link.revision_number', '=', 'r.revision_number');
            })
            ->join('gestion_guardian_account_links as account', 'account.guardian_account_link_key', '=', 'link.guardian_account_link_key')
            ->where('p.pre_enrollment_key', $preEnrollment)->whereIn('p.status', ['pending', 'in_review', 'formalized'])
            ->where(fn ($q) => StudentGuardianAccess::excludeBlocked($q, $db, 'p.student_key', 'account.platform_user_uuid'))
            ->where('account.platform_user_uuid', $actor)->where('account.status', 'active')->whereNull('account.revoked_at')
            ->where('link.status', 'active')->whereNull('link.revoked_at')
            ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                ->whereColumn('closure.source_year_key', 'p.academic_year_key')->where('closure.status', 'closed')))
            ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($q) => $q->where(function ($pre): void {
                $pre->where('p.status', 'formalized')->orWhere(fn ($other) => $other->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                    ->whereColumn('closure.destination_year_key', 'p.academic_year_key')->where('closure.status', 'closed')));
            }))
            ->where(function ($q): void {
                $q->where('p.status', '!=', 'formalized')->orWhereExists(function ($a): void {
                    $a->selectRaw('1')->from('gestion_enrollments as a')->whereColumn('a.student_key', 'p.student_key')
                        ->whereColumn('a.academic_year_key', 'p.academic_year_key')->whereIn('a.status', ['active', 'enrolled']);
                });
            })
            ->where(function ($q): void {
                $q->whereNotExists(function ($w): void {
                    $w->selectRaw('1')->from('gestion_enrollments as w')->whereColumn('w.student_key', 'p.student_key')
                        ->whereColumn('w.academic_year_key', 'p.academic_year_key')->where('w.status', 'withdrawn');
                })->orWhereExists(function ($a): void {
                    $a->selectRaw('1')->from('gestion_enrollments as a')->whereColumn('a.student_key', 'p.student_key')
                        ->whereColumn('a.academic_year_key', 'p.academic_year_key')->whereIn('a.status', ['active', 'enrolled']);
                });
            })
            ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
            ->exists();
    }
}
