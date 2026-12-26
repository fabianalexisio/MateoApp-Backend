<?php

namespace App\Enrollment;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Internal primitive; callers must authorize both sensitive sections before invoking it. */
final class PreEnrollmentSensitiveTransfer
{
    public function __construct(private readonly HealthRecordCipher $cipher, private readonly string $keyVersion) {}

    public function copy(ConnectionInterface $db, string $school, string $actor, string $pre, string $student, string $enrollment, string $date, array $snapshot, ?string $ip, bool $allowHealth, bool $allowDeclarations): void
    {
        $db->transaction(function () use ($db, $school, $actor, $pre, $student, $enrollment, $date, $snapshot, $ip, $allowHealth, $allowDeclarations): void {
            foreach (['health', 'declarations'] as $section) {
                $envelope = $snapshot['_sensitive_'.$section] ?? null;
                if ($envelope === null) {
                    continue;
                }
                if (($section === 'health' && ! $allowHealth) || ($section === 'declarations' && ! $allowDeclarations)) {
                    throw ValidationException::withMessages(['sensitive' => 'El colegio no tiene habilitado el acceso requerido para trasladar una sección sensible.']);
                }
                if (! is_array($envelope) || ! is_string($envelope['ciphertext'] ?? null) || ! is_string($envelope['sha256'] ?? null) || ! is_string($envelope['key_version'] ?? null)) {
                    throw new RuntimeException('La sección sensible requiere revisión.');
                }
                $bytes = base64_decode($envelope['ciphertext'], true);
                if ($bytes === false) {
                    throw new RuntimeException('La sección sensible requiere revisión.');
                }
                $data = $this->cipher->decrypt($bytes, $envelope['sha256'], $school, $pre, $pre, $envelope['key_version'], 'pre_enrollment_'.$section);
                $db->table('gestion_sensitive_access_events')->insert([
                    'sensitive_access_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor,
                    'staff_key' => null, 'resource_type' => 'pre_enrollment_'.$section, 'resource_key' => $pre,
                    'action' => 'read', 'reason' => 'Traspaso autorizado de prematrícula', 'ip_address' => $ip, 'occurred_at' => now(),
                ]);
                $type = $section === 'health' ? 'enrollment_health' : 'declaration_'.$enrollment;
                (new HealthRecordStore($this->cipher, $type))->createVersion($db, $school, $student, $actor, $date, $this->keyVersion, $data);
            }
        });
    }
}
