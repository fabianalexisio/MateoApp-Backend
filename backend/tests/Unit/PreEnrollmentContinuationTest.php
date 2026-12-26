<?php

namespace Tests\Unit;

use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentContinuation;
use App\Enrollment\PreEnrollmentCourseRoster;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PreEnrollmentContinuationTest extends TestCase
{
    private PreEnrollmentCipher $cipher;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key')->primary()]);
        Schema::create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key'), $t->string('academic_year_key')]);
        Schema::create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key')->primary(), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status'), $t->string('formalized_enrollment_key')->nullable(), $t->timestamp('updated_at')->nullable()]);
        Schema::create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->binary('payload_ciphertext'), $t->string('payload_sha256'), $t->string('encryption_key_version')]);
        Schema::create('gestion_pre_enrollment_confirmations', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number')]);
        Schema::create('gestion_pre_enrollment_events', fn (Blueprint $t) => [$t->string('pre_event_key'), $t->string('pre_enrollment_key'), $t->string('event_code'), $t->string('actor_platform_user_uuid'), $t->timestamp('occurred_at')]);
        Schema::create('gestion_audit_events', fn (Blueprint $t) => [$t->string('audit_event_key'), $t->string('actor_platform_user_uuid'), $t->string('actor_staff_key')->nullable(), $t->string('action'), $t->string('target_type'), $t->string('target_key'), $t->text('metadata_json'), $t->string('ip_address')->nullable(), $t->timestamp('occurred_at')]);
        DB::table('gestion_academic_years')->insert(['academic_year_key' => 'year']);
        DB::table('gestion_courses')->insert(['course_key' => 'course', 'academic_year_key' => 'year']);
        DB::table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => 'pre', 'academic_year_key' => 'year', 'course_key' => 'course', 'status' => 'in_review']);
        $this->cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        $sealed = $this->cipher->encrypt(['given_names' => 'Estudiante', 'paternal_surname' => 'Prueba'], 'school', 'pre', 1, 'v1');
        DB::table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 1, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => 'v1']);
        DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 1]);
    }

    public function test_hides_and_restores_the_record_without_losing_confirmation_or_history(): void
    {
        $service = new PreEnrollmentContinuation;
        $roster = new PreEnrollmentCourseRoster($this->cipher);
        self::assertSame(1, $roster->read(DB::connection(), 'school', 'year', 'course', 1)['total']);
        $service->change(DB::connection(), 'pre', 'year', 'course', 1, false, 'actor', null);
        self::assertSame(0, $roster->read(DB::connection(), 'school', 'year', 'course', 1)['total']);
        self::assertSame(1, $roster->read(DB::connection(), 'school', 'year', 'course', 1, true)['total']);
        self::assertSame(1, DB::table('gestion_pre_enrollment_confirmations')->count());
        $service->change(DB::connection(), 'pre', 'year', 'course', 1, true, 'actor', null);
        self::assertSame('in_review', DB::table('gestion_pre_enrollments')->value('status'));
        self::assertSame(1, $roster->read(DB::connection(), 'school', 'year', 'course', 1)['total']);
        self::assertSame(2, DB::table('gestion_audit_events')->count());
        self::assertSame(2, DB::table('gestion_pre_enrollment_events')->count());
    }

    public function test_does_not_change_a_formalized_enrollment(): void
    {
        DB::table('gestion_pre_enrollments')->update(['status' => 'formalized', 'formalized_enrollment_key' => 'enrollment']);
        self::assertSame(0, (new PreEnrollmentCourseRoster($this->cipher))->read(DB::connection(), 'school', 'year', 'course', 1)['total']);
        self::assertSame(1, DB::table('gestion_pre_enrollment_revisions')->count());
        self::assertSame(1, DB::table('gestion_pre_enrollment_confirmations')->count());
        try {
            (new PreEnrollmentContinuation)->change(DB::connection(), 'pre', 'year', 'course', 1, false, 'actor', null);
            self::fail('Una matrícula formalizada no puede eliminarse desde prematrícula.');
        } catch (ValidationException) {
            self::assertSame('formalized', DB::table('gestion_pre_enrollments')->value('status'));
        }
    }

    public function test_rejects_a_stale_revision_or_another_course(): void
    {
        $service = new PreEnrollmentContinuation;
        try {
            $service->change(DB::connection(), 'pre', 'year', 'course', 2, false, 'actor', null);
            self::fail('Debe rechazar revisiones antiguas.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }
        try {
            $service->change(DB::connection(), 'pre', 'year', 'other', 1, false, 'actor', null);
            self::fail('Debe rechazar otro curso.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }
        self::assertSame('in_review', DB::table('gestion_pre_enrollments')->value('status'));
    }

    public function test_rolls_back_if_audit_fails(): void
    {
        Schema::drop('gestion_audit_events');
        try {
            (new PreEnrollmentContinuation)->change(DB::connection(), 'pre', 'year', 'course', 1, false, 'actor', null);
            self::fail('Debe revertir si no se puede registrar la auditoría.');
        } catch (QueryException) {
            self::assertSame('in_review', DB::table('gestion_pre_enrollments')->value('status'));
            self::assertSame(0, DB::table('gestion_pre_enrollment_events')->count());
        }
    }
}
