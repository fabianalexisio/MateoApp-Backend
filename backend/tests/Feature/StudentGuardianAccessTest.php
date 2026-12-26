<?php

namespace Tests\Feature;

use App\Enrollment\StudentGuardianAccess;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\CatalogTestCase;

class StudentGuardianAccessTest extends CatalogTestCase
{
    public function test_restricts_one_student_and_restores_without_revoking_the_shared_account(): void
    {
        Schema::create('gestion_installations', fn (Blueprint $t) => $t->integer('installation_id'));
        Schema::create('gestion_enrollments', fn (Blueprint $t) => [$t->string('enrollment_key'), $t->string('academic_year_key'), $t->string('student_key'), $t->string('status')]);
        Schema::create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('given_names'), $t->string('document_type'), $t->string('document_number')]);
        Schema::create('gestion_guardians', fn (Blueprint $t) => [$t->string('guardian_key'), $t->string('person_key')]);
        Schema::create('gestion_student_guardians', fn (Blueprint $t) => [$t->string('student_key'), $t->string('guardian_key'), $t->boolean('is_primary_contact'), $t->date('effective_from'), $t->date('effective_until')->nullable()]);
        Schema::create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_account_link_key'), $t->string('guardian_key'), $t->string('platform_user_uuid'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_student_guardian_access', fn (Blueprint $t) => [$t->string('student_key'), $t->string('platform_user_uuid'), $t->string('status'), $t->string('changed_by_platform_user_uuid'), $t->timestamp('changed_at')]);
        Schema::create('gestion_audit_events', fn (Blueprint $t) => [$t->string('audit_event_key'), $t->string('actor_platform_user_uuid'), $t->string('actor_staff_key')->nullable(), $t->string('action'), $t->string('target_type'), $t->string('target_key'), $t->text('metadata_json'), $t->string('ip_address')->nullable(), $t->timestamp('occurred_at')]);
        $school = School::factory()->create(['status' => 'active']);
        $otherSchool = School::factory()->create(['status' => 'active']);
        $parent = User::factory()->create(['status' => 'active']);
        $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $parent->id, 'status' => 'active']);
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'guardian', 'granted_at' => now()]);
        DB::table('gestion_installations')->insert(['installation_id' => 1]);
        DB::table('gestion_people')->insert(['person_key' => 'person', 'given_names' => 'Persona', 'document_type' => 'rut', 'document_number' => '11111111-1']);
        DB::table('gestion_guardians')->insert(['guardian_key' => 'guardian', 'person_key' => 'person']);
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account', 'guardian_key' => 'guardian', 'platform_user_uuid' => $parent->uuid, 'status' => 'active']);
        foreach (['first', 'second'] as $student) {
            DB::table('gestion_student_guardians')->insert(['student_key' => $student, 'guardian_key' => 'guardian', 'is_primary_contact' => true, 'effective_from' => '2026-01-01']);
            DB::table('gestion_enrollments')->insert(['enrollment_key' => $student, 'academic_year_key' => 'year', 'student_key' => $student, 'status' => 'active']);
        }
        $service = new StudentGuardianAccess;
        $service->change(DB::connection(), $school->id, 'year', 'first', '2026-12-26', $parent->uuid, false, 'admin', null);
        self::assertSame('blocked', DB::table('gestion_student_guardian_access')->where('student_key', 'first')->value('status'));
        self::assertSame(0, DB::table('gestion_student_guardian_access')->where('student_key', 'second')->count());
        self::assertSame('active', DB::table('gestion_guardian_account_links')->value('status'));
        try {
            $service->change(DB::connection(), $otherSchool->id, 'year', 'first', '2026-12-26', $parent->uuid, true, 'admin', null);
            self::fail('Una membresía de otro colegio no debe autorizar la operación.');
        } catch (ValidationException) {
            self::assertSame('blocked', DB::table('gestion_student_guardian_access')->value('status'));
        }
        $service->change(DB::connection(), $school->id, 'year', 'first', '2026-12-26', $parent->uuid, true, 'admin', null);
        self::assertSame('allowed', DB::table('gestion_student_guardian_access')->value('status'));
        self::assertSame(2, DB::table('gestion_audit_events')->count());
    }
}
