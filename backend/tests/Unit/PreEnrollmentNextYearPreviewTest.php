<?php

namespace Tests\Unit;

use App\Enrollment\PreEnrollmentNextYearPreview;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PreEnrollmentNextYearPreviewTest extends TestCase
{
    public function test_plans_from_active_current_enrollments_without_creating_records(): void
    {
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->string('establishment_key')->default('school'), $t->integer('year_number'), $t->string('status')]);
        Schema::create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key'), $t->string('academic_year_key'), $t->string('name'), $t->string('status'), $t->string('education_level_code'), $t->string('grade_code')]);
        Schema::create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('given_names'), $t->string('paternal_surname')->nullable(), $t->string('maternal_surname')->nullable()]);
        Schema::create('gestion_students', fn (Blueprint $t) => [$t->string('student_key'), $t->string('person_key'), $t->string('status')]);
        Schema::create('gestion_enrollments', fn (Blueprint $t) => [$t->string('student_key'), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status')]);
        Schema::create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('student_key')->nullable(), $t->string('academic_year_key')]);
        DB::table('gestion_academic_years')->insert([['academic_year_key' => 'old', 'year_number' => 2027, 'status' => 'active'], ['academic_year_key' => 'new', 'year_number' => 2028, 'status' => 'preparation'], ['academic_year_key' => 'later', 'year_number' => 2029, 'status' => 'preparation']]);
        DB::table('gestion_courses')->insert([['course_key' => 'first', 'academic_year_key' => 'old', 'name' => '1°', 'status' => 'active', 'education_level_code' => 'basica', 'grade_code' => '1'], ['course_key' => 'second', 'academic_year_key' => 'new', 'name' => '2°', 'status' => 'active', 'education_level_code' => 'basica', 'grade_code' => '2']]);
        DB::table('gestion_people')->insert([['person_key' => 'p', 'given_names' => 'Estudiante'], ['person_key' => 'q', 'given_names' => 'Retirado']]);
        DB::table('gestion_students')->insert([['student_key' => 's', 'person_key' => 'p', 'status' => 'active'], ['student_key' => 't', 'person_key' => 'q', 'status' => 'active']]);
        DB::table('gestion_enrollments')->insert([['student_key' => 's', 'academic_year_key' => 'old', 'course_key' => 'first', 'status' => 'active'], ['student_key' => 't', 'academic_year_key' => 'old', 'course_key' => 'first', 'status' => 'withdrawn']]);
        $service = new PreEnrollmentNextYearPreview;
        $result = $service->assess(DB::connection(), 'old', 'new', 'first');
        self::assertFalse($result['writes_performed']);
        self::assertCount(1, $result['records']);
        self::assertSame('second', $result['records'][0]['suggested_courses'][0]['course_key']);
        self::assertTrue($result['records'][0]['requires_course_decision']);
        self::assertFalse($result['records'][0]['already_in_pre_enrollment']);
        DB::table('gestion_pre_enrollments')->insert(['student_key' => 's', 'academic_year_key' => 'new']);
        self::assertTrue($service->assess(DB::connection(), 'old', 'new')['records'][0]['already_in_pre_enrollment']);
        DB::table('gestion_pre_enrollments')->insert(['student_key' => null, 'academic_year_key' => 'new']);
        self::assertSame(1, $service->assess(DB::connection(), 'old', 'new')['unlinked_destination_records']);
        try {
            $service->assess(DB::connection(), 'old', 'later');
            self::fail('Años no consecutivos');
        } catch (ValidationException) {
        }
        try {
            $service->assess(DB::connection(), 'old', 'new', 'second');
            self::fail('Curso de otro año');
        } catch (ValidationException) {
        }
        self::assertSame(2, DB::table('gestion_pre_enrollments')->count());
    }
}
