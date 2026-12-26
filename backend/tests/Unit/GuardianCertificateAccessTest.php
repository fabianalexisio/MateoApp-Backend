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
        $access = new GuardianCertificateAccess;
        self::assertTrue($access->student(DB::connection(), 'parent', 'first', '2026-12-10'));
        self::assertTrue($access->student(DB::connection(), 'parent', 'second', '2026-12-10'));
        self::assertFalse($access->student(DB::connection(), 'parent', 'old', '2026-12-10'));
        self::assertFalse($access->student(DB::connection(), 'other', 'first', '2026-12-10'));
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
}
