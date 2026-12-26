<?php

namespace App\Enrollment;

use RuntimeException;

/** Authenticated snapshots bound to a school, record and immutable revision. */
final class PreEnrollmentCipher
{
    public function __construct(private readonly array $keys) {}

    public function encrypt(array $payload, string $school, string $record, int $revision, string $version): array
    {
        $plaintext = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($plaintext) > 65536) {
            throw new RuntimeException('La ficha supera el tamaño permitido.');
        }
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key($school, $version), OPENSSL_RAW_DATA, $nonce, $tag, $this->context($school, $record, $revision, $version), 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('No se pudo cifrar la prematrícula.');
        }
        $ciphertext = $nonce.$tag.$ciphertext;

        return ['ciphertext' => $ciphertext, 'sha256' => hash('sha256', $ciphertext), 'key_version' => $version];
    }

    public function decrypt(string $ciphertext, string $hash, string $school, string $record, int $revision, string $version): array
    {
        if (strlen($ciphertext) < 28 || ! hash_equals(hash('sha256', $ciphertext), $hash)) {
            throw new RuntimeException('No se pudo verificar la prematrícula.');
        }
        $plaintext = openssl_decrypt(substr($ciphertext, 28), 'aes-256-gcm', $this->key($school, $version), OPENSSL_RAW_DATA, substr($ciphertext, 0, 12), substr($ciphertext, 12, 16), $this->context($school, $record, $revision, $version));
        if ($plaintext === false) {
            throw new RuntimeException('No se pudo verificar la prematrícula.');
        }
        $result = json_decode($plaintext, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($result)) {
            throw new RuntimeException('No se pudo verificar la prematrícula.');
        }

        return $result;
    }

    private function key(string $school, string $version): string
    {
        $master = base64_decode($this->keys[$version] ?? '', true);
        if ($master === false || strlen($master) !== 32 || $school === '' || $version === '') {
            throw new RuntimeException('La clave de prematrícula no está configurada.');
        }

        return hash_hkdf('sha256', $master, 32, 'mateoapp/pre-enrollment/v1', $school);
    }

    private function context(string $school, string $record, int $revision, string $version): string
    {
        if ($record === '' || $revision < 1) {
            throw new RuntimeException('Identidad de prematrícula inválida.');
        }

        return json_encode(['mateoapp-pre-enrollment-v1', $school, $record, $revision, $version], JSON_THROW_ON_ERROR);
    }
}
