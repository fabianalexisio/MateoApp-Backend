<?php

namespace App\Documents;

use Illuminate\Database\ConnectionInterface;

/** The caller must also authorize the school membership and the documents plugin. */
final class GuardianCertificateAccess
{
    public function student(ConnectionInterface $db, string $actor, string $student, string $today): bool
    {
        return $db->table('gestion_student_guardians as link')
            ->join('gestion_guardian_account_links as account', 'account.guardian_key', '=', 'link.guardian_key')
            ->where('link.student_key', $student)->where('account.platform_user_uuid', $actor)
            ->where('account.status', 'active')->whereNull('account.revoked_at')
            ->where('link.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today))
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
            ->where('account.platform_user_uuid', $actor)->where('account.status', 'active')->whereNull('account.revoked_at')
            ->where('link.status', 'active')->whereNull('link.revoked_at')
            ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
            ->exists();
    }
}
