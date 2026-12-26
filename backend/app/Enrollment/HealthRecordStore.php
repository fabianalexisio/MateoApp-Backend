<?php

namespace App\Enrollment;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;

/** Persistence primitive. Callers must authorize access and establish a lawful purpose first. */
final class HealthRecordStore
{
    private const REASON = 'Gestión autorizada de antecedentes de salud';

    public function __construct(private readonly HealthRecordCipher $cipher, private readonly string $type = 'enrollment_health')
    {
        if ($type !== 'enrollment_health' && ! preg_match('/\Adeclaration_[0-9A-HJKMNP-TV-Z]{26}\z/', $type)) {
            throw new RuntimeException('Tipo de registro no válido.');
        }
    }

    public function read(ConnectionInterface $db, string $school, string $student, string $actor, string $date, string $purpose = 'health'): ?array
    {
        $this->validateDate($date);
        if (! in_array($purpose, ['health', 'pie', 'homeroom'], true)) {
            throw new RuntimeException('Finalidad de acceso no válida.');
        }

        return $db->transaction(function () use ($db, $school, $student, $actor, $date, $purpose): ?array {
            $this->lockStudent($db, $student);
            $rows = $db->table('gestion_student_health_records')->where('student_key', $student)
                ->where('health_record_type_code', $this->type)->where('effective_from', '<=', $date)
                ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', $date))
                ->lockForUpdate()->get();
            if ($rows->count() > 1) {
                throw new RuntimeException('Hay períodos de salud superpuestos.');
            }
            $row = $rows->first();
            $data = $row ? $this->cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school, $student, $row->student_health_record_key, $row->encryption_key_version, $this->type) : null;
            $this->audit($db, $actor, $student, 'read', $purpose);

            return $data;
        });
    }

    public function createVersion(ConnectionInterface $db, string $school, string $student, string $actor, string $date, string $keyVersion, array $data): string
    {
        $this->validateDate($date);

        return $db->transaction(function () use ($db, $school, $student, $actor, $date, $keyVersion, $data): string {
            $this->lockStudent($db, $student);
            $current = $db->table('gestion_student_health_records')->where('student_key', $student)
                ->where('health_record_type_code', $this->type)->whereNull('effective_until')->lockForUpdate()->get();
            $overlap = $db->table('gestion_student_health_records')->where('student_key', $student)
                ->where('health_record_type_code', $this->type)->whereNotNull('effective_until')
                ->where('effective_until', '>=', $date)->exists();
            if ($overlap || $current->count() > 1 || ($current->first() && $current->first()->effective_from > $date)) {
                throw new RuntimeException('No se puede crear un período de salud superpuesto.');
            }
            if ($current->first() && $current->first()->effective_from === $date) {
                $old = $current->first();
                $sealed = $this->cipher->encrypt($data, $school, $student, $old->student_health_record_key, $keyVersion, $this->type);
                $db->table('gestion_health_record_revisions')->insert(['health_revision_key' => (string) Str::ulid(),
                    'student_health_record_key' => $old->student_health_record_key, 'payload_ciphertext' => $old->payload_ciphertext,
                    'payload_sha256' => $old->payload_sha256, 'encryption_key_version' => $old->encryption_key_version,
                    'replaced_by_platform_user_uuid' => $actor, 'replaced_at' => now()]);
                $db->table('gestion_student_health_records')->where('student_health_record_key', $old->student_health_record_key)
                    ->update(['payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => $keyVersion, 'updated_at' => now()]);
                $this->audit($db, $actor, $student, 'write');

                return $old->student_health_record_key;
            }
            $record = (string) Str::ulid();
            $sealed = $this->cipher->encrypt($data, $school, $student, $record, $keyVersion, $this->type);
            if ($current->first()) {
                $db->table('gestion_student_health_records')->where('student_health_record_key', $current->first()->student_health_record_key)
                    ->update(['effective_until' => CarbonImmutable::parse($date)->subDay()->toDateString(), 'updated_at' => now()]);
            }
            $db->table('gestion_student_health_records')->insert(['student_health_record_key' => $record, 'student_key' => $student,
                'health_record_type_code' => $this->type, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'],
                'encryption_key_version' => $keyVersion, 'effective_from' => $date, 'effective_until' => null,
                'recorded_by_staff_key' => null, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit($db, $actor, $student, 'write');

            return $record;
        });
    }

    private function lockStudent(ConnectionInterface $db, string $student): void
    {
        if (! $db->table('gestion_students')->where('student_key', $student)->lockForUpdate()->first(['student_key'])) {
            throw new RuntimeException('Estudiante no encontrado.');
        }
    }

    private function validateDate(string $date): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
            throw new RuntimeException('La fecha del período no es válida.');
        }
    }

    private function audit(ConnectionInterface $db, string $actor, string $student, string $action, string $purpose = 'health'): void
    {
        if ($actor === '') {
            throw new RuntimeException('Falta identificar al responsable.');
        }
        $db->table('gestion_sensitive_access_events')->insert(['sensitive_access_event_key' => (string) Str::ulid(),
            'actor_platform_user_uuid' => $actor, 'staff_key' => null, 'resource_type' => $this->type,
            'resource_key' => $student, 'action' => $action, 'reason' => match ($purpose) {
                'pie' => 'Apoyo educativo PIE autorizado',
                'homeroom' => 'Apoyo educativo de jefatura autorizado',
                default => str_starts_with($this->type, 'declaration_') ? 'Gestión autorizada de declaraciones de matrícula' : self::REASON,
            }, 'ip_address' => null, 'occurred_at' => now()]);
    }
}
