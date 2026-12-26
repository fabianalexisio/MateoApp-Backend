<?php

namespace Tests\Unit;

use App\Documents\GuardianCertificateAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GuardianCertificateAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_guardian_account_links', function (Blueprint $t): void {
            $t->string('guardian_account_link_key');
            $t->string('guardian_key');
            $t->string('platform_user_uuid');
            $t->string('status');
            $t->timestamp('revoked_at')->nullable();
        });
        Schema::create('gestion_student_guardians', function (Blueprint $t): void {
            $t->string('student_key');
            $t->string('guardian_key');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
        });
        Schema::create('gestion_pre_enrollments', function (Blueprint $t): void {
            $t->string('pre_enrollment_key');
            $t->string('student_key')->nullable();
            $t->string('academic_year_key')->nullable();
            $t->string('status');
        });
        Schema::create('gestion_academic_years', function (Blueprint $t): void {
            $t->string('academic_year_key');
            $t->string('status');
        });
        Schema::create('gestion_enrollments', function (Blueprint $t): void {
            $t->string('student_key');
            $t->string('academic_year_key');
            $t->string('status');
        });
        Schema::create('gestion_pre_enrollment_annual_closures', function (Blueprint $t): void {
            $t->string('source_year_key');
            $t->string('destination_year_key');
            $t->string('status');
        });
        Schema::create('gestion_student_guardian_access', function (Blueprint $t): void {
            $t->string('student_key');
            $t->string('platform_user_uuid');
            $t->string('status');
        });
        Schema::create('gestion_pre_enrollment_revisions', function (Blueprint $t): void {
            $t->string('pre_enrollment_key');
            $t->integer('revision_number');
        });
        Schema::create('gestion_pre_guardian_links', function (Blueprint $t): void {
            $t->string('pre_enrollment_key');
            $t->integer('revision_number');
            $t->string('guardian_account_link_key');
            $t->string('status');
            $t->timestamp('revoked_at')->nullable();
        });
    }

    public function test_only_current_links_allow_a_guardian_to_access_each_child(): void
    {
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'a', 'guardian_key' => 'g', 'platform_user_uuid' => 'parent', 'status' => 'active']);
        DB::table('gestion_student_guardians')->insert([
            ['student_key' => 'first', 'guardian_key' => 'g', 'effective_from' => '2026-01-01', 'effective_until' => null],
            ['student_key' => 'second', 'guardian_key' => 'g', 'effective_from' => '2026-01-01', 'effective_until' => null],
            ['student_key' => 'old', 'guardian_key' => 'g', 'effective_from' => '2025-01-01', 'effective_until' => '2025-12-31'],
        ]);
        DB::table('gestion_academic_years')->insert(['academic_year_key' => 'year', 'status' => 'active']);
        DB::table('gestion_enrollments')->insert([
            ['student_key' => 'first', 'academic_year_key' => 'year', 'status' => 'active'],
            ['student_key' => 'second', 'academic_year_key' => 'year', 'status' => 'active'],
        ]);
        $access = new GuardianCertificateAccess;
        DB::table('gestion_student_guardian_access')->insert(['student_key' => 'first', 'platform_user_uuid' => 'parent', 'status' => 'blocked']);
        self::assertFalse($access->student(DB::connection(), 'parent', 'first', '2026-12-10'));
        self::assertTrue($access->student(DB::connection(), 'parent', 'second', '2026-12-10'));
        DB::table('gestion_student_guardian_access')->update(['status' => 'allowed']);
        self::assertTrue($access->student(DB::connection(), 'parent', 'first', '2026-12-10'));
        self::assertTrue($access->student(DB::connection(), 'parent', 'second', '2026-12-10'));
        self::assertFalse($access->student(DB::connection(), 'parent', 'old', '2026-12-10'));
        self::assertFalse($access->student(DB::connection(), 'other', 'first', '2026-12-10'));
        DB::table('gestion_enrollments')->where('student_key', 'first')->update(['status' => 'withdrawn']);
        self::assertFalse($access->student(DB::connection(), 'parent', 'first', '2026-12-10'));
        self::assertTrue($access->student(DB::connection(), 'parent', 'second', '2026-12-10'));
        DB::table('gestion_guardian_account_links')->update(['status' => 'revoked', 'revoked_at' => '2026-12-01 00:00:00']);
        self::assertFalse($access->student(DB::connection(), 'parent', 'first', '2026-12-10'));
    }

    public function test_pre_enrollment_requires_a_link_to_the_latest_revision(): void
    {
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'a', 'guardian_key' => 'g', 'platform_user_uuid' => 'parent', 'status' => 'active']);
        DB::table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => 'p', 'status' => 'pending']);
        DB::table('gestion_pre_enrollment_revisions')->insert([['pre_enrollment_key' => 'p', 'revision_number' => 1], ['pre_enrollment_key' => 'p', 'revision_number' => 2]]);
        DB::table('gestion_pre_guardian_links')->insert(['pre_enrollment_key' => 'p', 'revision_number' => 1, 'guardian_account_link_key' => 'a', 'status' => 'active']);
        $access = new GuardianCertificateAccess;
        self::assertFalse($access->preEnrollment(DB::connection(), 'parent', 'p'));
        DB::table('gestion_pre_guardian_links')->where('pre_enrollment_key', 'p')->update(['revision_number' => 2]);
        self::assertTrue($access->preEnrollment(DB::connection(), 'parent', 'p'));
        self::assertFalse($access->preEnrollment(DB::connection(), 'other', 'p'));
        DB::table('gestion_pre_guardian_links')->update(['status' => 'revoked', 'revoked_at' => '2026-12-01 00:00:00']);
        self::assertFalse($access->preEnrollment(DB::connection(), 'parent', 'p'));
    }

    public function test_closure_checks_each_child_and_reopening_restores_the_source_year(): void
    {
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'a', 'guardian_key' => 'g', 'platform_user_uuid' => 'parent', 'status' => 'active']);
        DB::table('gestion_student_guardians')->insert([
            ['student_key' => 'continues', 'guardian_key' => 'g', 'effective_from' => '2026-01-01'],
            ['student_key' => 'leaves', 'guardian_key' => 'g', 'effective_from' => '2026-01-01'],
        ]);
        DB::table('gestion_academic_years')->insert([['academic_year_key' => 'old', 'status' => 'active'], ['academic_year_key' => 'new', 'status' => 'preparation']]);
        DB::table('gestion_enrollments')->insert([
            ['student_key' => 'continues', 'academic_year_key' => 'old', 'status' => 'active'],
            ['student_key' => 'leaves', 'academic_year_key' => 'old', 'status' => 'active'],
            ['student_key' => 'continues', 'academic_year_key' => 'new', 'status' => 'active'],
        ]);
        DB::table('gestion_pre_enrollment_annual_closures')->insert(['source_year_key' => 'old', 'destination_year_key' => 'new', 'status' => 'closed']);
        $access = new GuardianCertificateAccess;
        self::assertTrue($access->student(DB::connection(), 'parent', 'continues', '2026-12-26'));
        self::assertFalse($access->student(DB::connection(), 'parent', 'leaves', '2026-12-26'));
        DB::table('gestion_pre_enrollment_annual_closures')->update(['status' => 'reopened']);
        self::assertTrue($access->student(DB::connection(), 'parent', 'leaves', '2026-12-26'));
    }
}
