<?php

namespace Tests\Unit;

use App\Enrollment\GuardianSchoolEligibility;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GuardianSchoolEligibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->string('status')]);
        Schema::create('gestion_enrollments', fn (Blueprint $t) => [$t->string('student_key'), $t->string('academic_year_key'), $t->string('status')]);
        Schema::create('gestion_student_guardians', fn (Blueprint $t) => [$t->string('student_key'), $t->string('guardian_key'), $t->date('effective_from'), $t->date('effective_until')->nullable()]);
        Schema::create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_account_link_key'), $t->string('guardian_key'), $t->string('platform_user_uuid'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->string('student_key')->nullable(), $t->string('academic_year_key'), $t->string('status')]);
        Schema::create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number')]);
        Schema::create('gestion_pre_guardian_links', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->string('guardian_account_link_key'), $t->integer('revision_number'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_pre_enrollment_annual_closures', fn (Blueprint $t) => [$t->string('source_year_key'), $t->string('destination_year_key'), $t->string('status')]);
        Schema::create('gestion_student_guardian_access', fn (Blueprint $t) => [$t->string('student_key'), $t->string('platform_user_uuid'), $t->string('status')]);
        DB::table('gestion_academic_years')->insert([['academic_year_key' => 'old', 'status' => 'active'], ['academic_year_key' => 'new', 'status' => 'preparation']]);
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account', 'guardian_key' => 'guardian', 'platform_user_uuid' => 'parent', 'status' => 'active']);
        DB::table('gestion_student_guardians')->insert([
            ['student_key' => 'first', 'guardian_key' => 'guardian', 'effective_from' => '2026-01-01'],
            ['student_key' => 'second', 'guardian_key' => 'guardian', 'effective_from' => '2026-01-01'],
        ]);
    }

    public function test_closure_preserves_a_sibling_and_reopening_restores_the_previous_year(): void
    {
        DB::table('gestion_enrollments')->insert([
            ['student_key' => 'first', 'academic_year_key' => 'old', 'status' => 'active'],
            ['student_key' => 'second', 'academic_year_key' => 'new', 'status' => 'active'],
        ]);
        DB::table('gestion_pre_enrollment_annual_closures')->insert(['source_year_key' => 'old', 'destination_year_key' => 'new', 'status' => 'closed']);
        $eligibility = new GuardianSchoolEligibility;
        self::assertTrue($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
        DB::table('gestion_enrollments')->where('student_key', 'second')->update(['status' => 'withdrawn']);
        self::assertFalse($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
        self::assertFalse($eligibility->allows(DB::connection(), 'another-parent', '2026-12-26'));
        DB::table('gestion_pre_enrollment_annual_closures')->update(['status' => 'reopened']);
        self::assertTrue($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
    }

    public function test_pending_current_revision_is_excluded_after_withdrawal(): void
    {
        DB::table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => 'pre', 'student_key' => 'first', 'academic_year_key' => 'new', 'status' => 'pending']);
        DB::table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 1]);
        DB::table('gestion_pre_guardian_links')->insert(['pre_enrollment_key' => 'pre', 'guardian_account_link_key' => 'account', 'revision_number' => 1, 'status' => 'active']);
        $eligibility = new GuardianSchoolEligibility;
        self::assertTrue($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
        DB::table('gestion_enrollments')->insert(['student_key' => 'first', 'academic_year_key' => 'new', 'status' => 'withdrawn']);
        self::assertFalse($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
        DB::table('gestion_enrollments')->where('student_key', 'first')->update(['status' => 'active']);
        self::assertTrue($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
    }

    public function test_blocking_one_child_preserves_access_through_a_sibling(): void
    {
        DB::table('gestion_enrollments')->insert([
            ['student_key' => 'first', 'academic_year_key' => 'new', 'status' => 'active'],
            ['student_key' => 'second', 'academic_year_key' => 'new', 'status' => 'active'],
        ]);
        DB::table('gestion_student_guardian_access')->insert(['student_key' => 'first', 'platform_user_uuid' => 'parent', 'status' => 'blocked']);
        $eligibility = new GuardianSchoolEligibility;
        self::assertTrue($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
        DB::table('gestion_enrollments')->where('student_key', 'second')->update(['status' => 'withdrawn']);
        self::assertFalse($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
        DB::table('gestion_student_guardian_access')->update(['status' => 'allowed']);
        self::assertTrue($eligibility->allows(DB::connection(), 'parent', '2026-12-26'));
    }
}
