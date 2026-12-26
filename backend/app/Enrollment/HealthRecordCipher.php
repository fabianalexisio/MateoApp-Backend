<?php

namespace App\Enrollment;

use JsonException;
use RuntimeException;

/** Authenticated encryption for a single school and student health record. */
final class HealthRecordCipher
{
    /** @param array<string, string> $keys Base64-encoded 256-bit keys, indexed by version. */
    public function __construct(private readonly array $keys) {}

    /** @return array{ciphertext: string, sha256: string, key_version: string} */
    public function encrypt(array $data, string $school, string $student, string $record, string $version, string $type = 'enrollment_health'): array
    {
        $plaintext = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($plaintext) > 65536) {
            throw new RuntimeException('El registro supera el tamaño permitido.');
        }
        $key = $this->key($school, $student, $record, $version);
        $nonce = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $this->context($school, $student, $record, $version, $type), 16);
        if ($encrypted === false || strlen($tag) !== 16) {
            throw new RuntimeException('No se pudo cifrar el registro.');
        }
        $ciphertext = $nonce.$tag.$encrypted;

        return ['ciphertext' => $ciphertext, 'sha256' => hash('sha256', $ciphertext), 'key_version' => $version];
    }

    public function decrypt(string $ciphertext, string $sha256, string $school, string $student, string $record, string $version, string $type = 'enrollment_health'): array
    {
        if (strlen($ciphertext) < 28 || ! hash_equals(hash('sha256', $ciphertext), $sha256)) {
            throw new RuntimeException('El registro cifrado no pudo verificarse.');
        }
        $key = $this->key($school, $student, $record, $version);
        $plaintext = openssl_decrypt(substr($ciphertext, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($ciphertext, 0, 12), substr($ciphertext, 12, 16), $this->context($school, $student, $record, $version, $type));
        if ($plaintext === false) {
            throw new RuntimeException('El registro cifrado no pudo verificarse.');
        }
        try {
            $data = json_decode($plaintext, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('El registro cifrado no pudo verificarse.');
        }
        if (! is_array($data)) {
            throw new RuntimeException('El registro cifrado no pudo verificarse.');
        }

        return $data;
    }

    private function key(string $school, string $student, string $record, string $version): string
    {
        $encoded = $this->keys[$version] ?? '';
        $master = base64_decode($encoded, true);
        if ($master === false || strlen($master) !== 32 || $school === '' || $student === '' || $record === '' || $version === '') {
            throw new RuntimeException('La clave de salud no está configurada correctamente.');
        }

        return hash_hkdf('sha256', $master, 32, 'mateoapp/health-record/v1', $school);
    }

    private function context(string $school, string $student, string $record, string $version, string $type): string
    {
        return json_encode(['mateoapp-health-v2', $school, $student, $record, $version, $type], JSON_THROW_ON_ERROR);
    }
}
