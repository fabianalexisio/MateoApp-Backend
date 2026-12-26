<?php

namespace Tests\Unit;

use App\Documents\RegularStudentCertificateData;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RegularStudentCertificateDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_students', fn (Blueprint $t) => [$t->string('student_key'), $t->string('person_key')]);
        Schema::create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('given_names'), $t->string('paternal_surname'), $t->string('maternal_surname')->nullable(), $t->string('document_number')]);
        Schema::create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->integer('year_number')]);
        Schema::create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key'), $t->string('academic_year_key'), $t->string('name')]);
        Schema::create('gestion_enrollments', fn (Blueprint $t) => [$t->string('enrollment_key'), $t->string('student_key'), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status'), $t->date('enrolled_on')->nullable()]);
        Schema::create('gestion_enrollment_profiles', fn (Blueprint $t) => [$t->string('enrollment_key'), $t->string('declared_sex')->nullable()]);
        Schema::create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->string('student_key')->nullable(), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status')]);
        Schema::create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->binary('payload_ciphertext'), $t->string('payload_sha256'), $t->string('encryption_key_version')]);
        Schema::create('gestion_pre_enrollment_confirmations', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number')]);
        DB::table('gestion_students')->insert(['student_key' => 's', 'person_key' => 'p']);
        DB::table('gestion_people')->insert(['person_key' => 'p', 'given_names' => 'Estudiante', 'paternal_surname' => 'Prueba', 'document_number' => 'TEST']);
        DB::table('gestion_academic_years')->insert([['academic_year_key' => 'y26', 'year_number' => 2026], ['academic_year_key' => 'y27', 'year_number' => 2027]]);
        DB::table('gestion_courses')->insert([['course_key' => 'c26', 'academic_year_key' => 'y26', 'name' => '2 Básico'], ['course_key' => 'c27', 'academic_year_key' => 'y27', 'name' => '3 Básico']]);
        DB::table('gestion_enrollments')->insert(['enrollment_key' => 'e', 'student_key' => 's', 'academic_year_key' => 'y26', 'course_key' => 'c26', 'status' => 'active', 'enrolled_on' => '2026-03-01']);
        DB::table('gestion_enrollment_profiles')->insert(['enrollment_key' => 'e', 'declared_sex' => 'F']);
        DB::table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => 'pre', 'student_key' => 's', 'academic_year_key' => 'y27', 'course_key' => 'c27', 'status' => 'pending']);
        DB::table('gestion_pre_enrollment_revisions')->insert([['pre_enrollment_key' => 'pre', 'revision_number' => 1, 'payload_ciphertext' => 'test', 'payload_sha256' => 'test', 'encryption_key_version' => 'test'], ['pre_enrollment_key' => 'pre', 'revision_number' => 2, 'payload_ciphertext' => 'test', 'payload_sha256' => 'test', 'encryption_key_version' => 'test']]);
    }

    public function test_only_confirmation_of_latest_revision_is_accepted(): void
    {
        DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 1]);
        $service = app(RegularStudentCertificateData::class);
        $data = $service->prepare(DB::connection(), 'school', 'student', 's', '2026-12-10');
        self::assertStringContainsString('2º Año de Educación General Básica', $data['text']);
        self::assertStringContainsString('Se encuentra matriculada', $data['text']);
        self::assertStringNotContainsString('2027', $data['text']);
        DB::table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 2]);
        $data = $service->prepare(DB::connection(), 'school', 'student', 's', '2026-12-10');
        self::assertStringContainsString('3 Básico', $data['text']);
        self::assertStringContainsString('Además, se encuentra matriculada para el Año Escolar 2027 en 3 Básico de nuestro Establecimiento Educacional.', $data['text']);
        $data = $service->prepare(DB::connection(), 'school', 'student', 's', '2027-01-01');
        self::assertStringNotContainsString('2026', $data['text']);
        self::assertStringContainsString('2027', $data['text']);
    }

    public function test_future_enrollment_remains_available_after_transfer_and_does_not_claim_current_attendance(): void
    {
        DB::table('gestion_enrollments')->insert(['enrollment_key' => 'next', 'student_key' => 's', 'academic_year_key' => 'y27', 'course_key' => 'c27', 'status' => 'active', 'enrolled_on' => '2026-12-10']);
        $service = app(RegularStudentCertificateData::class);
        $data = $service->prepare(DB::connection(), 'school', 'student', 's', '2026-12-10');
        self::assertStringContainsString('cursando actualmente', $data['text']);
        self::assertStringContainsString('Año Escolar 2027 en 3 Básico', $data['text']);

        DB::table('gestion_enrollments')->where('enrollment_key', 'e')->delete();
        $data = $service->prepare(DB::connection(), 'school', 'student', 's', '2026-12-10');
        self::assertStringContainsString('Año Escolar 2027 en 3 Básico', $data['text']);
        self::assertStringNotContainsString('cursando actualmente', $data['text']);

        DB::table('gestion_enrollments')->where('enrollment_key', 'next')->update(['status' => 'withdrawn']);
        $this->expectException(ValidationException::class);
        $service->prepare(DB::connection(), 'school', 'student', 's', '2026-12-10');
    }
}
