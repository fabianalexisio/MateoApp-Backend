<?php

namespace Tests\Unit;

use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentCourseChange;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PreEnrollmentCourseChangeTest extends TestCase
{
    private PreEnrollmentCipher $cipher;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key')->primary(), $t->string('status')]);
        Schema::create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key'), $t->string('academic_year_key'), $t->string('status'), $t->string('name'), $t->string('grade_code')->nullable()]);
        Schema::create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key')->primary(), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status'), $t->string('formalized_enrollment_key')->nullable(), $t->timestamp('updated_at')->nullable()]);
        Schema::create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->binary('payload_ciphertext'), $t->string('payload_sha256'), $t->string('encryption_key_version')]);
        Schema::create('gestion_pre_enrollment_confirmations', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number')]);
        Schema::create('gestion_pre_enrollment_events', fn (Blueprint $t) => [$t->string('pre_event_key'), $t->string('pre_enrollment_key'), $t->string('event_code'), $t->string('actor_platform_user_uuid'), $t->timestamp('occurred_at')]);
        Schema::create('gestion_audit_events', fn (Blueprint $t) => [$t->string('audit_event_key'), $t->string('actor_platform_user_uuid'), $t->string('actor_staff_key')->nullable(), $t->string('action'), $t->string('target_type'), $t->string('target_key'), $t->text('metadata_json'), $t->string('ip_address')->nullable(), $t->timestamp('occurred_at')]);
        DB::table('gestion_academic_years')->insert(['academic_year_key' => 'year', 'status' => 'active']);
        DB::table('gestion_courses')->insert(['course_key' => 'course', 'academic_year_key' => 'year', 'status' => 'active', 'name' => '1 Básico']);
        DB::table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => 'pre', 'academic_year_key' => 'year', 'course_key' => 'course', 'status' => 'in_review']);
        $this->cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        $sealed = $this->cipher->encrypt(['given_names' => 'Estudiante', 'paternal_surname' => 'Prueba'], 'school', 'pre', 1, 'v1');
        DB::table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 1, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => 'v1']);
        DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 1]);
    }

    public function test_moves_confirmed_record_and_preserves_confirmation_and_revision(): void
    {
        DB::table('gestion_courses')->insert(['course_key' => 'target', 'academic_year_key' => 'year', 'status' => 'active', 'name' => '2 Básico']);
        (new PreEnrollmentCourseChange)->change(DB::connection(), 'pre', 'year', 'course', 'target', 1, 'actor', null);
        self::assertSame('target', DB::table('gestion_pre_enrollments')->value('course_key'));
        self::assertSame('in_review', DB::table('gestion_pre_enrollments')->value('status'));
        self::assertSame(1, DB::table('gestion_pre_enrollment_confirmations')->count());
        self::assertSame(1, DB::table('gestion_pre_enrollment_revisions')->count());
        self::assertSame('course_changed', DB::table('gestion_pre_enrollment_events')->value('event_code'));
        self::assertSame('course', json_decode(DB::table('gestion_audit_events')->value('metadata_json'), true)['from_course']);
    }

    public function test_rejects_stale_or_ineligible_records_and_destinations(): void
    {
        DB::table('gestion_courses')->insert(['course_key' => 'target', 'academic_year_key' => 'year', 'status' => 'active', 'name' => '2 Básico']);
        $service = new PreEnrollmentCourseChange;
        foreach ([['old', 'target', 1], ['course', 'target', 2]] as [$source, $dest, $revision]) {
            try {
                $service->change(DB::connection(), 'pre', 'year', $source, $dest, $revision, 'actor', null);
                self::fail('Expected conflict');
            } catch (HttpException $e) {
                self::assertSame(409, $e->getStatusCode());
            }
        }
        DB::table('gestion_courses')->where('course_key', 'target')->update(['grade_code' => 'nt1']);
        try {
            $service->change(DB::connection(), 'pre', 'year', 'course', 'target', 1, 'actor', null);
            self::fail('Expected validation');
        } catch (ValidationException) {
        }
        DB::table('gestion_courses')->where('course_key', 'target')->update(['grade_code' => null, 'academic_year_key' => 'other']);
        try {
            $service->change(DB::connection(), 'pre', 'year', 'course', 'target', 1, 'actor', null);
            self::fail('Expected validation');
        } catch (ValidationException) {
        }
        DB::table('gestion_courses')->where('course_key', 'target')->update(['academic_year_key' => 'year']);
        DB::table('gestion_pre_enrollments')->update(['status' => 'formalized']);
        try {
            $service->change(DB::connection(), 'pre', 'year', 'course', 'target', 1, 'actor', null);
            self::fail('Expected validation');
        } catch (ValidationException) {
        }
        self::assertSame('course', DB::table('gestion_pre_enrollments')->value('course_key'));
    }

    public function test_rolls_back_when_audit_fails(): void
    {
        DB::table('gestion_courses')->insert(['course_key' => 'target', 'academic_year_key' => 'year', 'status' => 'active', 'name' => '2 Básico']);
        Schema::drop('gestion_audit_events');
        try {
            (new PreEnrollmentCourseChange)->change(DB::connection(), 'pre', 'year', 'course', 'target', 1, 'actor', null);
            self::fail('Expected failure');
        } catch (QueryException) {
        }
        self::assertSame('course', DB::table('gestion_pre_enrollments')->value('course_key'));
        self::assertSame(0, DB::table('gestion_pre_enrollment_events')->count());
    }
}
