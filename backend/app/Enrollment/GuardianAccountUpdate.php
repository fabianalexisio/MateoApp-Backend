<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/** Verifica la ficha escolar antes de modificar una cuenta del Catálogo. */
final class GuardianAccountUpdate
{
    public function __construct(private readonly PreEnrollmentGuardianLinks $links, private readonly GuardianAccountEditor $editor) {}

    public function update(ConnectionInterface $db, int $schoolId, string $schoolUuid, string $year, string $preKey, int $revision, int $actorId, array $data, ?string $ip): void
    {
        $db->transaction(function () use ($db, $schoolId, $schoolUuid, $year, $preKey, $revision, $actorId, $data, $ip): void {
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $preKey)->where('academic_year_key', $year)->lockForUpdate()->first();
            if (! $pre || $pre->status === 'not_continuing') {
                throw ValidationException::withMessages(['pre_enrollment' => 'La prematrícula no está disponible.']);
            }
            $verified = $this->links->verifiedAccountAndRun($db, $schoolUuid, $year, $preKey, $revision);
            if (array_key_exists('password', $data)) {
                GuardianAccountProvisioner::validatePassword($verified['run'], $data['password']);
            }
            $this->editor->update($schoolId, $verified['uuid'], $actorId, $data, $ip);
        });
    }
}
