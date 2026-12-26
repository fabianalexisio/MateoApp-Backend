<?php

namespace Tests\Unit;

use App\Enrollment\HealthRecordCipher;
use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentGuardianResolution;
use App\Enrollment\PreEnrollmentGuardianTransfer;
use App\Enrollment\PreEnrollmentSensitiveTransfer;
use App\Enrollment\PreEnrollmentTransfer;
use App\Enrollment\PreEnrollmentTransferPreview;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PreEnrollmentGuardianTransferTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('given_names'), $t->string('document_type')->nullable(), $t->string('document_number')->nullable(), $t->string('email')->nullable(), $t->string('phone')->nullable(), $t->timestamps()]);
        Schema::create('gestion_guardians', fn (Blueprint $t) => [$t->string('guardian_key'), $t->string('person_key'), $t->timestamps()]);
        Schema::create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_account_link_key'), $t->string('guardian_key'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_pre_guardian_links', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->string('guardian_account_link_key'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_student_guardians', fn (Blueprint $t) => [$t->string('student_guardian_key'), $t->string('student_key'), $t->string('guardian_key'), $t->string('relationship_label')->nullable(), $t->boolean('is_primary_contact'), $t->boolean('is_alternate_contact'), $t->boolean('is_emergency_contact'), $t->date('effective_from'), $t->date('effective_until')->nullable(), $t->timestamp('created_at')]);
        Schema::create('gestion_guardian_contact_profiles', fn (Blueprint $t) => [$t->string('student_guardian_key'), $t->string('declared_nationality')->nullable(), $t->string('address_line')->nullable(), $t->string('education_level')->nullable(), $t->string('occupation')->nullable(), $t->string('work_schedule')->nullable(), $t->timestamps()]);
    }

    public function test_transfers_incomplete_named_contact_and_reuses_verified_account_without_run(): void
    {
        DB::table('gestion_people')->insert(['person_key' => 'p', 'given_names' => 'Contacto vinculado']);
        DB::table('gestion_guardians')->insert(['guardian_key' => 'g', 'person_key' => 'p']);
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account', 'guardian_key' => 'g', 'status' => 'active']);
        DB::table('gestion_pre_guardian_links')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 1, 'guardian_account_link_key' => 'account', 'status' => 'active']);
        $contacts = [['given_names' => 'Contacto vinculado', 'is_primary_contact' => true], ['given_names' => 'Suplente', 'is_alternate_contact' => true, 'profile' => ['occupation' => 'Oficio']]];
        (new PreEnrollmentGuardianTransfer(new PreEnrollmentGuardianResolution))->copy(DB::connection(), 'pre', 1, 'student', 'student-person', '2027-01-01', $contacts);
        self::assertSame(2, DB::table('gestion_student_guardians')->count());
        self::assertSame('g', DB::table('gestion_student_guardians')->where('is_primary_contact', true)->value('guardian_key'));
        self::assertNull(DB::table('gestion_people')->where('given_names', 'Suplente')->value('document_number'));
        self::assertSame('Oficio', DB::table('gestion_guardian_contact_profiles')->value('occupation'));
    }

    public function test_contact_with_only_role_remains_available_without_invented_name_or_document(): void
    {
        (new PreEnrollmentGuardianTransfer(new PreEnrollmentGuardianResolution))->copy(DB::connection(), 'pre', 1, 'student', 'student-person', '2027-01-01', [['is_primary_contact' => true]]);
        self::assertSame('', DB::table('gestion_people')->value('given_names'));
        self::assertNull(DB::table('gestion_people')->value('document_number'));
        self::assertSame(1, DB::table('gestion_student_guardians')->where('is_primary_contact', true)->count());
    }

    public function test_reuses_existing_guardian_and_student_link_without_modifying_identity_or_account(): void
    {
        DB::table('gestion_people')->insert(['person_key' => 'p', 'given_names' => 'Nombre guardado', 'document_type' => 'rut', 'document_number' => '12.345.678-5', 'email' => 'original@example.test']);
        DB::table('gestion_guardians')->insert(['guardian_key' => 'g', 'person_key' => 'p']);
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account', 'guardian_key' => 'g', 'status' => 'active']);
        DB::table('gestion_student_guardians')->insert(['student_guardian_key' => 'link', 'student_key' => 'student', 'guardian_key' => 'g', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false, 'effective_from' => '2026-01-01', 'created_at' => now()]);
        (new PreEnrollmentGuardianTransfer(new PreEnrollmentGuardianResolution))->copy(DB::connection(), 'pre', 1, 'student', 'student-person', '2027-01-01', [['given_names' => 'Nombre ficha', 'document_number' => '12345678-5', 'email' => 'otro@example.test', 'is_primary_contact' => true]]);
        self::assertSame(1, DB::table('gestion_people')->count());
        self::assertSame('Nombre guardado', DB::table('gestion_people')->value('given_names'));
        self::assertSame('original@example.test', DB::table('gestion_people')->value('email'));
        self::assertSame('account', DB::table('gestion_guardian_account_links')->value('guardian_account_link_key'));
        self::assertSame(1, DB::table('gestion_student_guardians')->count());
    }

    public function test_same_guardian_in_multiple_contact_roles_has_one_link_and_combined_roles(): void
    {
        DB::table('gestion_people')->insert(['person_key' => 'p', 'given_names' => 'Apoderado', 'document_type' => 'rut', 'document_number' => '12.345.678-5']);
        DB::table('gestion_guardians')->insert(['guardian_key' => 'g', 'person_key' => 'p']);
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account', 'guardian_key' => 'g', 'status' => 'active']);
        (new PreEnrollmentGuardianTransfer(new PreEnrollmentGuardianResolution))->copy(DB::connection(), 'pre', 1, 'student', 'student-person', '2027-01-01', [
            ['document_number' => '12345678-5', 'is_primary_contact' => true, 'profile' => ['occupation' => 'Oficio']],
            ['document_number' => '12.345.678-5', 'is_emergency_contact' => true, 'profile' => ['address_line' => 'Dirección']],
        ]);
        $link = DB::table('gestion_student_guardians')->first();
        self::assertSame(1, DB::table('gestion_student_guardians')->count());
        self::assertTrue((bool) $link->is_primary_contact);
        self::assertTrue((bool) $link->is_emergency_contact);
        self::assertSame('Oficio', DB::table('gestion_guardian_contact_profiles')->value('occupation'));
        self::assertSame('Dirección', DB::table('gestion_guardian_contact_profiles')->value('address_line'));
        self::assertSame('account', DB::table('gestion_guardian_account_links')->value('guardian_account_link_key'));
    }

    public function test_conflicting_duplicate_profile_uses_primary_contact_without_blocking_transfer(): void
    {
        DB::table('gestion_people')->insert(['person_key' => 'p', 'given_names' => 'Apoderado', 'document_type' => 'rut', 'document_number' => '12.345.678-5']);
        DB::table('gestion_guardians')->insert(['guardian_key' => 'g', 'person_key' => 'p']);
        (new PreEnrollmentGuardianTransfer(new PreEnrollmentGuardianResolution))->copy(DB::connection(), 'pre', 1, 'student', 'student-person', '2027-01-01', [
            ['document_number' => '12345678-5', 'is_emergency_contact' => true, 'profile' => ['occupation' => 'Otro valor', 'address_line' => 'Dirección']],
            ['document_number' => '12345678-5', 'is_primary_contact' => true, 'profile' => ['occupation' => 'Valor principal']],
        ]);
        self::assertSame(1, DB::table('gestion_student_guardians')->count());
        self::assertSame('Valor principal', DB::table('gestion_guardian_contact_profiles')->value('occupation'));
        self::assertSame('Dirección', DB::table('gestion_guardian_contact_profiles')->value('address_line'));
    }

    public function test_conflict_reverts_every_contact(): void
    {
        $transfer = new PreEnrollmentGuardianTransfer(new PreEnrollmentGuardianResolution);
        try {
            $transfer->copy(DB::connection(), 'pre', 1, 'student', 'student-person', '2027-01-01', [['given_names' => 'Uno', 'is_primary_contact' => true], ['given_names' => 'Dos', 'is_primary_contact' => true]]);
            self::fail('Debe rechazar dos contactos principales.');
        } catch (ValidationException) {
            self::assertSame(0, DB::table('gestion_people')->count());
            self::assertSame(0, DB::table('gestion_student_guardians')->count());
        }
    }

    public function test_batch_creates_confirmed_enrollment_and_retries_without_duplicates(): void
    {
        Schema::create('gestion_installations', fn (Blueprint $t) => [$t->integer('installation_id'), $t->string('school_uuid'), $t->string('timezone')]);
        Schema::create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->string('status')]);
        Schema::create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key'), $t->string('academic_year_key'), $t->string('name'), $t->string('status'), $t->integer('capacity')->nullable()]);
        Schema::create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->string('academic_year_key'), $t->string('course_key'), $t->string('student_key')->nullable(), $t->string('status'), $t->string('formalized_enrollment_key')->nullable(), $t->timestamp('updated_at')->nullable()]);
        Schema::create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->binary('payload_ciphertext'), $t->string('payload_sha256'), $t->string('encryption_key_version')]);
        Schema::create('gestion_pre_enrollment_confirmations', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->timestamp('confirmed_at')]);
        Schema::create('gestion_pre_enrollment_events', fn (Blueprint $t) => [$t->string('pre_event_key'), $t->string('pre_enrollment_key'), $t->string('event_code'), $t->string('actor_platform_user_uuid'), $t->timestamp('occurred_at')]);
        Schema::create('gestion_students', fn (Blueprint $t) => [$t->string('student_key'), $t->string('person_key'), $t->string('status'), $t->timestamps()]);
        Schema::create('gestion_person_addresses', fn (Blueprint $t) => [$t->string('person_address_key'), $t->string('person_key'), $t->string('address_type_code'), $t->string('address_line'), $t->string('commune_code')->nullable(), $t->string('region_code')->nullable(), $t->string('country_code'), $t->boolean('is_primary'), $t->date('effective_from'), $t->timestamps()]);
        Schema::create('gestion_enrollments', fn (Blueprint $t) => [$t->string('enrollment_key'), $t->string('academic_year_key'), $t->string('course_key'), $t->string('student_key'), $t->date('enrolled_on'), $t->date('started_on'), $t->string('enrollment_kind_code'), $t->string('status'), $t->string('recorded_by_platform_user_uuid'), $t->timestamps()]);
        Schema::create('gestion_enrollment_profiles', fn (Blueprint $t) => [$t->string('enrollment_key'), $t->boolean('is_new_student'), $t->timestamps()]);
        Schema::create('gestion_enrollment_course_periods', fn (Blueprint $t) => [$t->string('enrollment_course_period_key'), $t->string('enrollment_key'), $t->string('course_key'), $t->date('effective_from'), $t->string('recorded_by_platform_user_uuid'), $t->timestamp('recorded_at')]);
        Schema::create('gestion_enrollment_status_events', fn (Blueprint $t) => [$t->string('enrollment_status_event_key'), $t->string('enrollment_key'), $t->string('status_code'), $t->date('effective_on'), $t->string('recorded_by_platform_user_uuid'), $t->timestamp('recorded_at')]);
        Schema::create('gestion_audit_events', fn (Blueprint $t) => [$t->string('audit_event_key'), $t->string('actor_platform_user_uuid'), $t->string('actor_staff_key')->nullable(), $t->string('action'), $t->string('target_type'), $t->string('target_key'), $t->text('metadata_json'), $t->string('ip_address')->nullable(), $t->timestamp('occurred_at')]);
        DB::table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => 'school', 'timezone' => 'America/Santiago']);
        DB::table('gestion_academic_years')->insert(['academic_year_key' => 'year', 'status' => 'active']);
        DB::table('gestion_courses')->insert(['course_key' => 'course', 'academic_year_key' => 'year', 'name' => '1 Básico', 'status' => 'active', 'capacity' => 2]);
        $cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        foreach (['confirmed', 'pending'] as $key) {
            DB::table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $key, 'academic_year_key' => 'year', 'course_key' => 'course', 'status' => 'pending']);
            $sealed = $cipher->encrypt(['given_names' => 'Estudiante', 'guardians' => [['given_names' => 'Apoderado', 'is_primary_contact' => true]]], 'school', $key, 1, 'v1');
            DB::table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $key, 'revision_number' => 1, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => 'v1']);
            if ($key === 'confirmed') {
                DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => $key, 'revision_number' => 1, 'confirmed_at' => '2026-12-15 15:00:00']);
            }
        }
        $health = new HealthRecordCipher(['v1' => base64_encode(random_bytes(32))]);
        $service = new PreEnrollmentTransfer($cipher, new PreEnrollmentGuardianTransfer(new PreEnrollmentGuardianResolution), new PreEnrollmentSensitiveTransfer($health, 'v1'));
        $preview = new PreEnrollmentTransferPreview($cipher);
        $fingerprint = fn ($course = null) => PreEnrollmentTransferPreview::fingerprint($preview->assess(DB::connection(), 'school', 'year', $course));
        try {
            $service->commit(DB::connection(), 'another-school', 'actor', 'year', null, '2026-12-18', null, true, true, $fingerprint());
            self::fail('No debe acceder al colegio equivocado.');
        } catch (ValidationException) {
            self::assertSame(0, DB::table('gestion_enrollments')->count());
        }
        try {
            $service->commit(DB::connection(), 'school', 'actor', 'year', null, '2026-12-18', null, true, true, str_repeat('0', 64));
            self::fail('No debe aceptar una revisión desactualizada.');
        } catch (ValidationException) {
            self::assertSame(0, DB::table('gestion_enrollments')->count());
        }
        $result = $service->commit(DB::connection(), 'school', 'actor', 'year', null, '2026-12-18', null, true, true, $fingerprint());
        self::assertSame(1, $result['transferred']);
        self::assertSame('formalized', DB::table('gestion_pre_enrollments')->where('pre_enrollment_key', 'confirmed')->value('status'));
        self::assertSame('pending', DB::table('gestion_pre_enrollments')->where('pre_enrollment_key', 'pending')->value('status'));
        self::assertSame('2026-12-15', DB::table('gestion_enrollments')->value('enrolled_on'));
        self::assertSame(1, DB::table('gestion_student_guardians')->count());
        self::assertSame(0, $service->commit(DB::connection(), 'school', 'actor', 'year', null, '2026-12-18', null, true, true, $fingerprint())['transferred']);
        self::assertSame(1, DB::table('gestion_enrollments')->count());
        DB::table('gestion_courses')->update(['capacity' => 4]);
        DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => 'pending', 'revision_number' => 1, 'confirmed_at' => '2026-12-15 15:00:00']);
        DB::table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => 'z-conflict', 'academic_year_key' => 'year', 'course_key' => 'course', 'status' => 'pending']);
        $bad = $cipher->encrypt(['given_names' => 'Otro', 'guardians' => [['given_names' => 'Uno', 'is_primary_contact' => true], ['given_names' => 'Dos', 'is_primary_contact' => true]]], 'school', 'z-conflict', 1, 'v1');
        DB::table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => 'z-conflict', 'revision_number' => 1, 'payload_ciphertext' => $bad['ciphertext'], 'payload_sha256' => $bad['sha256'], 'encryption_key_version' => 'v1']);
        DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => 'z-conflict', 'revision_number' => 1, 'confirmed_at' => '2026-12-15 15:00:00']);
        try {
            $service->commit(DB::connection(), 'school', 'actor', 'year', 'course', '2026-12-18', null, true, true, $fingerprint('course'));
            self::fail('Un contacto conflictivo debe revertir el lote.');
        } catch (ValidationException) {
            self::assertSame(1, DB::table('gestion_enrollments')->count());
            self::assertSame('pending', DB::table('gestion_pre_enrollments')->where('pre_enrollment_key', 'pending')->value('status'));
            self::assertSame(1, DB::table('gestion_audit_events')->count());
        }
    }
}
