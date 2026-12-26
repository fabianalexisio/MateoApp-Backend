<?php

namespace Tests\Unit;

use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentTransferPreview;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PreEnrollmentTransferPreviewTest extends TestCase
{
    public function test_read_only_preview_only_includes_confirmed_and_handles_capacity(): void
    {
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->string('status')]);
        Schema::create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key'), $t->string('academic_year_key'), $t->string('status'), $t->integer('capacity')->nullable()]);
        Schema::create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->string('academic_year_key'), $t->string('course_key'), $t->string('student_key')->nullable(), $t->string('status'), $t->string('formalized_enrollment_key')->nullable()]);
        Schema::create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->binary('payload_ciphertext'), $t->string('payload_sha256'), $t->string('encryption_key_version')]);
        Schema::create('gestion_pre_enrollment_confirmations', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number')]);
        Schema::create('gestion_enrollments', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->string('course_key'), $t->string('student_key'), $t->string('status')]);
        Schema::create('gestion_students', fn (Blueprint $t) => [$t->string('student_key'), $t->string('person_key')]);
        Schema::create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('document_type')->nullable(), $t->string('document_number')->nullable()]);
        DB::table('gestion_academic_years')->insert(['academic_year_key' => 'year', 'status' => 'active']);
        DB::table('gestion_courses')->insert(['course_key' => 'course', 'academic_year_key' => 'year', 'status' => 'active', 'capacity' => 1]);
        $cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        foreach (['first', 'second', 'pending'] as $key) {
            DB::table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $key, 'academic_year_key' => 'year', 'course_key' => 'course', 'status' => 'pending']);
            $sealed = $cipher->encrypt(['given_names' => 'Estudiante'], 'school', $key, 1, 'v1');
            DB::table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $key, 'revision_number' => 1, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => 'v1']);
            if ($key !== 'pending') {
                DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => $key, 'revision_number' => 1]);
            }
        }
        $service = new PreEnrollmentTransferPreview($cipher);
        $preview = $service->assess(DB::connection(), 'school', 'year', 'course');
        self::assertSame(2, $preview['confirmed']);
        self::assertSame(0, $preview['ready']);
        self::assertSame(2, $preview['requires_review']);
        self::assertFalse($preview['writes_performed']);
        self::assertSame(0, DB::table('gestion_enrollments')->count());
        DB::table('gestion_courses')->update(['capacity' => 2]);
        self::assertSame(2, $service->assess(DB::connection(), 'school', 'year')['ready']);
        $new = $cipher->encrypt(['given_names' => 'Actualizado'], 'school', 'first', 2, 'v1');
        DB::table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => 'first', 'revision_number' => 2, 'payload_ciphertext' => $new['ciphertext'], 'payload_sha256' => $new['sha256'], 'encryption_key_version' => 'v1']);
        self::assertSame(1, $service->assess(DB::connection(), 'school', 'year')['confirmed']);
        DB::table('gestion_people')->insert(['person_key' => 'existing', 'document_type' => 'passport', 'document_number' => 'ABC']);
        $duplicate = $cipher->encrypt(['given_names' => 'Estudiante', 'document_type' => 'passport', 'document_number' => 'ABC'], 'school', 'second', 2, 'v1');
        DB::table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => 'second', 'revision_number' => 2, 'payload_ciphertext' => $duplicate['ciphertext'], 'payload_sha256' => $duplicate['sha256'], 'encryption_key_version' => 'v1']);
        DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => 'second', 'revision_number' => 2]);
        $conflict = $service->assess(DB::connection(), 'school', 'year');
        self::assertSame(1, $conflict['requires_review']);
        self::assertStringContainsString('conciliación', $conflict['records'][0]['issues'][0]);
    }
}
