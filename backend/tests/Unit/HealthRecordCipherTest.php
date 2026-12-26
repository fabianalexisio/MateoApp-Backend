<?php

namespace Tests\Unit;

use App\Enrollment\HealthRecordCipher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class HealthRecordCipherTest extends TestCase
{
    public function test_encrypts_and_authenticates_context_and_ciphertext(): void
    {
        $cipher = new HealthRecordCipher(['v1' => base64_encode(random_bytes(32))]);
        $data = ['allergy' => 'ejemplo sintético'];
        $first = $cipher->encrypt($data, 'school-a', 'student-a', 'record-a', 'v1');
        $second = $cipher->encrypt($data, 'school-a', 'student-a', 'record-a', 'v1');
        self::assertStringNotContainsString('ejemplo sintético', $first['ciphertext']);
        self::assertNotSame($first['ciphertext'], $second['ciphertext']);
        self::assertSame($data, $cipher->decrypt($first['ciphertext'], $first['sha256'], 'school-a', 'student-a', 'record-a', 'v1'));
        foreach ([['school-b', 'student-a', 'record-a'], ['school-a', 'student-b', 'record-a'], ['school-a', 'student-a', 'record-b']] as [$school, $student, $record]) {
            try {
                $cipher->decrypt($first['ciphertext'], $first['sha256'], $school, $student, $record, 'v1');
                self::fail('El contexto incorrecto debe rechazarse.');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
        try {
            $cipher->decrypt($first['ciphertext'], $first['sha256'], 'school-a', 'student-a', 'record-a', 'v1', 'declaration_01AAAAAAAAAAAAAAAAAAAAAAAA');
            self::fail('El cambio de tipo debe rechazarse.');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
        $tampered = $first['ciphertext'];
        $tampered[30] = chr(ord($tampered[30]) ^ 1);
        $this->expectException(RuntimeException::class);
        $cipher->decrypt($tampered, hash('sha256', $tampered), 'school-a', 'student-a', 'record-a', 'v1');
    }

    public function test_missing_or_invalid_key_fails_closed(): void
    {
        $cipher = new HealthRecordCipher(['v1' => base64_encode('short')]);
        $this->expectException(RuntimeException::class);
        $cipher->encrypt(['test' => true], 'school', 'student', 'record', 'v1');
    }

    public function test_key_versions_can_coexist_during_rotation(): void
    {
        $keys = ['v1' => base64_encode(random_bytes(32)), 'v2' => base64_encode(random_bytes(32))];
        $cipher = new HealthRecordCipher($keys);
        $old = $cipher->encrypt(['test' => 'anterior'], 'school', 'student', 'record', 'v1');
        $new = $cipher->encrypt(['test' => 'actual'], 'school', 'student', 'record', 'v2');
        self::assertSame('anterior', $cipher->decrypt($old['ciphertext'], $old['sha256'], 'school', 'student', 'record', 'v1')['test']);
        self::assertSame('actual', $cipher->decrypt($new['ciphertext'], $new['sha256'], 'school', 'student', 'record', 'v2')['test']);
        $this->expectException(RuntimeException::class);
        $cipher->decrypt($old['ciphertext'], $old['sha256'], 'school', 'student', 'record', 'v2');
    }
}
