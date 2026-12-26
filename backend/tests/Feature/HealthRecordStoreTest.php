<?php

namespace Tests\Feature;

use App\Enrollment\HealthRecordCipher;
use App\Enrollment\HealthRecordStore;
use App\Enrollment\PreEnrollmentSensitiveTransfer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class HealthRecordStoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_students', function (Blueprint $t): void {
            $t->string('student_key')->primary();
        });
        Schema::create('gestion_student_health_records', function (Blueprint $t): void {
            $t->string('student_health_record_key')->primary();
            $t->string('student_key');
            $t->string('health_record_type_code');
            $t->binary('payload_ciphertext');
            $t->string('payload_sha256');
            $t->string('encryption_key_version');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->string('recorded_by_staff_key')->nullable();
            $t->timestamps();
        });
        Schema::create('gestion_sensitive_access_events', function (Blueprint $t): void {
            $t->string('sensitive_access_event_key')->primary();
            $t->string('actor_platform_user_uuid');
            $t->string('staff_key')->nullable();
            $t->string('resource_type');
            $t->string('resource_key');
            $t->string('action');
            $t->string('reason');
            $t->string('ip_address')->nullable();
            $t->timestamp('occurred_at');
        });
        Schema::create('gestion_health_record_revisions', function (Blueprint $t): void {
            $t->string('health_revision_key')->primary();
            $t->string('student_health_record_key');
            $t->binary('payload_ciphertext');
            $t->string('payload_sha256');
            $t->string('encryption_key_version');
            $t->string('replaced_by_platform_user_uuid');
            $t->timestamp('replaced_at');
        });
        DB::table('gestion_students')->insert(['student_key' => 'student']);
    }

    public function test_pre_enrollment_sensitive_sections_are_reciphered_and_corruption_rolls_back(): void
    {
        $cipher = new HealthRecordCipher(['v1' => base64_encode(random_bytes(32))]);
        $health = $cipher->encrypt(['allergies' => 'dato sintético'], 'school', 'pre', 'pre', 'v1', 'pre_enrollment_health');
        $decl = $cipher->encrypt(['image_permission' => 'no'], 'school', 'pre', 'pre', 'v1', 'pre_enrollment_declarations');
        $envelope = fn ($sealed) => ['ciphertext' => base64_encode($sealed['ciphertext']), 'sha256' => $sealed['sha256'], 'key_version' => 'v1'];
        $snapshot = ['_sensitive_health' => $envelope($health), '_sensitive_declarations' => $envelope($decl)];
        $id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
        $transfer = new PreEnrollmentSensitiveTransfer($cipher, 'v1');
        try {
            $transfer->copy(DB::connection(), 'school', 'actor', 'pre', 'student', $id, '2027-01-01', $snapshot, null, true, false);
            self::fail('Las declaraciones requieren autorización explícita.');
        } catch (ValidationException) {
            self::assertSame(0, DB::table('gestion_student_health_records')->count());
            self::assertSame(0, DB::table('gestion_sensitive_access_events')->count());
        }
        $broken = $snapshot;
        $broken['_sensitive_declarations']['sha256'] = str_repeat('0', 64);
        try {
            $transfer->copy(DB::connection(), 'school', 'actor', 'pre', 'student', $id, '2027-01-01', $broken, null, true, true);
            self::fail('Una sección adulterada debe impedir el traspaso.');
        } catch (RuntimeException) {
            self::assertSame(0, DB::table('gestion_student_health_records')->count());
            self::assertSame(0, DB::table('gestion_sensitive_access_events')->count());
        }
        $transfer->copy(DB::connection(), 'school', 'actor', 'pre', 'student', $id, '2027-01-01', $snapshot, null, true, true);
        self::assertSame('dato sintético', (new HealthRecordStore($cipher))->read(DB::connection(), 'school', 'student', 'actor', '2027-01-01')['allergies']);
        self::assertSame('no', (new HealthRecordStore($cipher, 'declaration_'.$id))->read(DB::connection(), 'school', 'student', 'actor', '2027-01-01')['image_permission']);
        self::assertSame(2, DB::table('gestion_sensitive_access_events')->where('resource_key', 'pre')->count());
    }

    public function test_versions_are_encrypted_audited_and_context_bound(): void
    {
        $store = new HealthRecordStore(new HealthRecordCipher(['v1' => base64_encode(random_bytes(32))]));
        $db = DB::connection();
        $store->createVersion($db, 'school', 'student', 'actor', '2027-03-01', 'v1', ['allergy' => 'dato sintético']);
        $store->createVersion($db, 'school', 'student', 'actor', '2027-04-01', 'v1', ['allergy' => 'corrección sintética']);
        self::assertSame('dato sintético', $store->read($db, 'school', 'student', 'actor', '2027-03-15')['allergy']);
        self::assertSame('corrección sintética', $store->read($db, 'school', 'student', 'actor', '2027-04-02')['allergy']);
        self::assertSame('2027-03-31', $db->table('gestion_student_health_records')->orderBy('effective_from')->first()->effective_until);
        self::assertSame(4, $db->table('gestion_sensitive_access_events')->count());
        self::assertStringNotContainsString('sintético', $db->table('gestion_student_health_records')->first()->payload_ciphertext);
        try {
            $store->read($db, 'other-school', 'student', 'actor', '2027-04-02');
            self::fail('El contexto de otro colegio debe rechazarse.');
        } catch (RuntimeException) {
            self::assertSame(4, $db->table('gestion_sensitive_access_events')->count());
        }
    }

    public function test_failed_audit_rolls_back_new_version(): void
    {
        $store = new HealthRecordStore(new HealthRecordCipher(['v1' => base64_encode(random_bytes(32))]));
        $db = DB::connection();
        $store->createVersion($db, 'school', 'student', 'actor', '2027-03-01', 'v1', ['allergy' => 'dato sintético']);
        try {
            $store->createVersion($db, 'school', 'student', '', '2027-04-01', 'v1', ['allergy' => 'nuevo dato']);
            self::fail('Sin responsable debe fallar.');
        } catch (RuntimeException) {
            self::assertSame(1, $db->table('gestion_student_health_records')->count());
            self::assertNull($db->table('gestion_student_health_records')->first()->effective_until);
        }
        try {
            $store->createVersion($db, 'school', 'student', '', '2027-03-01', 'v1', ['allergy' => 'corrección']);
            self::fail('La revisión sin responsable debe fallar.');
        } catch (RuntimeException) {
            self::assertSame(0, $db->table('gestion_health_record_revisions')->count());
            self::assertSame('dato sintético', $store->read($db, 'school', 'student', 'actor', '2027-03-01')['allergy']);
        }
    }

    public function test_same_day_correction_preserves_encrypted_revision_and_rejects_invalid_dates(): void
    {
        $store = new HealthRecordStore(new HealthRecordCipher(['v1' => base64_encode(random_bytes(32))]));
        $db = DB::connection();
        $store->createVersion($db, 'school', 'student', 'actor', '2027-03-01', 'v1', ['allergy' => 'dato sintético']);
        $store->createVersion($db, 'school', 'student', 'actor', '2027-03-01', 'v1', ['allergy' => 'corrección sintética']);
        self::assertSame(1, $db->table('gestion_health_record_revisions')->count());
        self::assertStringNotContainsString('sintético', $db->table('gestion_health_record_revisions')->first()->payload_ciphertext);
        self::assertSame('corrección sintética', $store->read($db, 'school', 'student', 'actor', '2027-03-01')['allergy']);
        foreach (['2027-02-28', '2027-02-30'] as $date) {
            try {
                $store->createVersion($db, 'school', 'student', 'actor', $date, 'v1', []);
                self::fail('No debe aceptar el período.');
            } catch (RuntimeException) {
                self::assertSame(1, $db->table('gestion_student_health_records')->count());
                self::assertSame(3, $db->table('gestion_sensitive_access_events')->count());
            }
        }
    }
}
