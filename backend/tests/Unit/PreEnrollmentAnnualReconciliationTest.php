<?php

namespace Tests\Unit;

use App\Enrollment\PreEnrollmentAnnualReconciliation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PreEnrollmentAnnualReconciliationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->string('establishment_key'), $t->integer('year_number'), $t->string('status'), $t->date('ends_on')->nullable()]);
        Schema::create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('given_names'), $t->string('paternal_surname')->nullable(), $t->string('maternal_surname')->nullable()]);
        Schema::create('gestion_students', fn (Blueprint $t) => [$t->string('student_key'), $t->string('person_key')]);
        Schema::create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key'), $t->string('name')]);
        Schema::create('gestion_enrollments', fn (Blueprint $t) => [$t->string('enrollment_key'), $t->string('student_key'), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status')]);
        Schema::create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->string('student_key')->nullable(), $t->string('academic_year_key'), $t->string('course_key')->nullable(), $t->string('status'), $t->string('formalized_enrollment_key')->nullable()]);
        Schema::create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number')]);
        Schema::create('gestion_pre_guardian_links', fn (Blueprint $t) => [$t->string('pre_guardian_link_key'), $t->string('pre_enrollment_key'), $t->string('guardian_account_link_key'), $t->integer('revision_number'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_account_link_key'), $t->string('guardian_key'), $t->string('platform_user_uuid'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_guardians', fn (Blueprint $t) => [$t->string('guardian_key'), $t->string('person_key')]);
        Schema::create('gestion_student_guardians', fn (Blueprint $t) => [$t->string('student_guardian_key'), $t->string('student_key'), $t->string('guardian_key'), $t->boolean('is_primary_contact'), $t->date('effective_from'), $t->date('effective_until')->nullable()]);
        Schema::create('gestion_pre_enrollment_annual_closures', fn (Blueprint $t) => [$t->string('source_year_key'), $t->string('destination_year_key'), $t->string('status'), $t->string('closed_by_platform_user_uuid'), $t->timestamp('closed_at'), $t->string('reopened_by_platform_user_uuid')->nullable(), $t->timestamp('reopened_at')->nullable()]);
        Schema::create('gestion_installations', fn (Blueprint $t) => [$t->integer('installation_id'), $t->string('school_uuid')]);
        Schema::create('gestion_pre_enrollment_family_access', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->boolean('is_enabled'), $t->string('updated_by_platform_user_uuid'), $t->timestamp('updated_at')]);
        Schema::create('gestion_audit_events', fn (Blueprint $t) => [$t->string('audit_event_key'), $t->string('actor_platform_user_uuid'), $t->string('actor_staff_key')->nullable(), $t->string('action'), $t->string('target_type'), $t->string('target_key'), $t->text('metadata_json'), $t->string('ip_address')->nullable(), $t->timestamp('occurred_at')]);
        Schema::create('users', fn (Blueprint $t) => [$t->integer('id'), $t->string('uuid'), $t->string('status')]);
        Schema::create('school_memberships', fn (Blueprint $t) => [$t->integer('id'), $t->integer('school_id'), $t->integer('user_id'), $t->string('status')]);
        Schema::create('school_membership_roles', fn (Blueprint $t) => [$t->integer('membership_id'), $t->string('role_key')]);
        DB::table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => 'school-uuid']);
        DB::table('gestion_academic_years')->insert([
            ['academic_year_key' => 'old', 'establishment_key' => 'school', 'year_number' => 2027, 'status' => 'active'],
            ['academic_year_key' => 'new', 'establishment_key' => 'school', 'year_number' => 2028, 'status' => 'preparation'],
            ['academic_year_key' => 'other', 'establishment_key' => 'other-school', 'year_number' => 2028, 'status' => 'preparation'],
        ]);
        DB::table('gestion_people')->insert(['person_key' => 'person', 'given_names' => 'Estudiante']);
        DB::table('gestion_students')->insert(['student_key' => 'student', 'person_key' => 'person']);
        DB::table('gestion_student_guardians')->insert(['student_guardian_key' => 'contact', 'student_key' => 'student', 'guardian_key' => 'guardian', 'is_primary_contact' => true, 'effective_from' => '2026-01-01']);
        DB::table('gestion_courses')->insert(['course_key' => 'course', 'name' => 'Curso']);
        DB::table('gestion_enrollments')->insert(['enrollment_key' => 'old-enrollment', 'student_key' => 'student', 'academic_year_key' => 'old', 'course_key' => 'course', 'status' => 'active']);
    }

    public function test_unresolved_students_block_closure_and_duplicate_destination_is_rejected(): void
    {
        $service = new PreEnrollmentAnnualReconciliation;
        $before = $service->preview(DB::connection(), 1, 'school-uuid', 'old', 'new', '2027-12-26');
        self::assertSame('undecided', $before['records'][0]['status']);
        self::assertFalse($before['can_close']);
        self::assertFalse($before['writes_performed']);
        DB::table('gestion_enrollments')->insert(['enrollment_key' => 'new-enrollment', 'student_key' => 'student', 'academic_year_key' => 'new', 'course_key' => 'course', 'status' => 'active']);
        $ready = $service->preview(DB::connection(), 1, 'school-uuid', 'old', 'new', '2027-12-26');
        self::assertTrue($ready['can_close']);
        self::assertSame('enrolled', $ready['records'][0]['status']);
        self::assertNotSame($before['fingerprint'], $ready['fingerprint']);
        DB::table('gestion_enrollments')->insert(['enrollment_key' => 'duplicate', 'student_key' => 'student', 'academic_year_key' => 'new', 'course_key' => 'course', 'status' => 'active']);
        $duplicate = $service->preview(DB::connection(), 1, 'school-uuid', 'old', 'new', '2027-12-26');
        self::assertFalse($duplicate['can_close']);
        self::assertSame(1, $duplicate['duplicate_destinations']);
    }

    public function test_years_must_belong_to_the_same_establishment(): void
    {
        $this->expectException(ValidationException::class);
        (new PreEnrollmentAnnualReconciliation)->preview(DB::connection(), 1, 'school-uuid', 'old', 'other', '2027-12-26');
    }

    public function test_close_and_reopen_are_audited_and_do_not_reenable_family_access(): void
    {
        DB::table('gestion_enrollments')->insert(['enrollment_key' => 'new-enrollment', 'student_key' => 'student', 'academic_year_key' => 'new', 'course_key' => 'course', 'status' => 'active']);
        $service = new PreEnrollmentAnnualReconciliation;
        $preview = $service->preview(DB::connection(), 1, 'school-uuid', 'old', 'new', '2027-12-26');
        $closed = DB::transaction(fn () => $service->close(DB::connection(), 1, 'school-uuid', 'old', 'new', '2027-12-26', $preview['fingerprint'], 'actor', null));
        self::assertTrue($closed['closed']);
        self::assertSame('closed', DB::table('gestion_pre_enrollment_annual_closures')->value('status'));
        self::assertEquals(0, DB::table('gestion_pre_enrollment_family_access')->value('is_enabled'));
        $reopened = $service->reopen(DB::connection(), 'school-uuid', 'old', 'new', 'actor', null);
        self::assertTrue($reopened['reopened']);
        self::assertSame('reopened', DB::table('gestion_pre_enrollment_annual_closures')->value('status'));
        self::assertEquals(0, DB::table('gestion_pre_enrollment_family_access')->value('is_enabled'));
        self::assertSame(2, DB::table('gestion_audit_events')->count());
    }

    public function test_changed_destination_prevents_a_stale_closure(): void
    {
        DB::table('gestion_enrollments')->insert(['enrollment_key' => 'new-enrollment', 'student_key' => 'student', 'academic_year_key' => 'new', 'course_key' => 'course', 'status' => 'active']);
        $service = new PreEnrollmentAnnualReconciliation;
        $preview = $service->preview(DB::connection(), 1, 'school-uuid', 'old', 'new', '2027-12-26');
        DB::table('gestion_enrollments')->where('enrollment_key', 'new-enrollment')->update(['status' => 'withdrawn']);
        try {
            DB::transaction(fn () => $service->close(DB::connection(), 1, 'school-uuid', 'old', 'new', '2027-12-26', $preview['fingerprint'], 'actor', null));
            self::fail('El cierre con datos cambiados debe rechazarse.');
        } catch (ValidationException) {
            self::assertSame(0, DB::table('gestion_pre_enrollment_annual_closures')->count());
        }
    }
}
