<?php

namespace Tests\Feature;

use App\Enrollment\HealthRecordCipher;
use App\Enrollment\PreEnrollmentCipher;
use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\CatalogTestCase;

class AdminPreEnrollmentRemoteCompatibilityTest extends CatalogTestCase
{
    public function test_admin_edits_unlinked_and_linked_pending_records_on_server_baseline(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $guardian = User::factory()->create()->refresh();
        $other = User::factory()->create()->refresh();
        $admin = User::factory()->create()->refresh();
        Schema::create('school_institutional_logos', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('school_id'), $t->string('storage_path')]);
        foreach ([[$guardian, 'guardian'], [$other, 'guardian'], [$admin, 'school_admin']] as [$user, $role]) {
            $id = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $user->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('school_membership_roles')->insert(['membership_id' => $id, 'role_key' => $role, 'granted_at' => now()]);
        }
        $module = DB::table('platform_modules')->insertGetId(['module_key' => 'enrollment', 'name' => 'Matrícula', 'category' => 'academic', 'description' => 'Prueba', 'current_version' => '1', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'enrollment', 'platform_module_id' => $module, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        $file = tempnam(sys_get_temp_dir(), 'mateo_family_');
        $connection = 'family_school_test';
        config(['database.connections.'.$connection => ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''], 'school-databases.allowed_drivers' => ['sqlite'], 'school-databases.allowed_hosts' => ['localhost']]);
        try {
            $schema = Schema::connection($connection);
            $schema->create('gestion_installations', fn (Blueprint $t) => [$t->integer('installation_id')->primary(), $t->string('school_uuid'), $t->string('timezone')->default('America/Santiago')]);
            $schema->create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key')->primary(), $t->integer('year_number'), $t->string('status')]);
            $schema->create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key')->primary(), $t->string('academic_year_key'), $t->string('name'), $t->string('status')->default('active'), $t->string('education_level_code')->nullable()]);
            $schema->create('gestion_pre_enrollment_family_access', fn (Blueprint $t) => [$t->string('academic_year_key')->primary(), $t->boolean('is_enabled'), $t->string('updated_by_platform_user_uuid'), $t->timestamp('updated_at')]);
            $schema->create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key')->primary(), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status'), $t->string('student_key')->nullable(), $t->string('formalized_enrollment_key')->nullable(), $t->timestamp('updated_at')->nullable()]);
            $schema->create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->binary('payload_ciphertext'), $t->string('payload_sha256'), $t->string('encryption_key_version'), $t->string('recorded_by_platform_user_uuid'), $t->timestamp('recorded_at')]);
            $schema->create('gestion_pre_guardian_links', fn (Blueprint $t) => [$t->string('pre_guardian_link_key')->primary(), $t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->string('guardian_account_link_key'), $t->string('status'), $t->string('linked_by_platform_user_uuid'), $t->timestamp('linked_at'), $t->string('revoked_by_platform_user_uuid')->nullable(), $t->timestamp('revoked_at')->nullable()]);
            $schema->create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('document_type')->nullable(), $t->string('document_number')->nullable(), $t->string('given_names')->nullable(), $t->string('paternal_surname')->nullable(), $t->string('maternal_surname')->nullable(), $t->string('first_given_name')->nullable(), $t->string('other_given_names')->nullable(), $t->string('email')->nullable(), $t->string('phone')->nullable(), $t->timestamp('updated_at')->nullable()]);
            $schema->create('gestion_guardians', fn (Blueprint $t) => [$t->string('guardian_key'), $t->string('person_key')]);
            $schema->create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_key')->nullable(), $t->string('guardian_account_link_key'), $t->string('platform_user_uuid'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
            $schema->create('gestion_pre_enrollment_confirmations', fn (Blueprint $t) => [$t->string('pre_confirmation_key'), $t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->string('guardian_account_link_key')->nullable(), $t->string('student_guardian_key')->nullable(), $t->string('pre_guardian_link_key')->nullable(), $t->string('confirmed_by_platform_user_uuid'), $t->timestamp('confirmed_at')]);
            $schema->create('gestion_pre_guardian_reviews', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number')]);
            $schema->create('gestion_pre_enrollment_events', fn (Blueprint $t) => [$t->string('pre_event_key'), $t->string('pre_enrollment_key'), $t->string('event_code'), $t->string('actor_platform_user_uuid'), $t->timestamp('occurred_at')]);
            $schema->create('gestion_audit_events', fn (Blueprint $t) => [$t->string('audit_event_key'), $t->string('actor_platform_user_uuid'), $t->string('actor_staff_key')->nullable(), $t->string('action'), $t->string('target_type'), $t->string('target_key'), $t->text('metadata_json'), $t->string('ip_address')->nullable(), $t->timestamp('occurred_at')]);
            $schema->create('gestion_sensitive_access_events', fn (Blueprint $t) => [$t->string('sensitive_access_event_key'), $t->string('actor_platform_user_uuid'), $t->string('staff_key')->nullable(), $t->string('resource_type'), $t->string('resource_key'), $t->string('action'), $t->string('reason'), $t->string('ip_address')->nullable(), $t->timestamp('occurred_at')]);
            $year = (string) Str::ulid();
            $course = (string) Str::ulid();
            $key = (string) Str::ulid();
            $secret = base64_encode(random_bytes(32));
            config(['pre-enrollment.enabled_schools' => [$school->uuid], 'pre-enrollment.key_version' => 'v1', 'pre-enrollment.keys' => ['v1' => $secret]]);
            $db = DB::connection($connection);
            $db->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid]);
            $db->table('gestion_academic_years')->insert(['academic_year_key' => $year, 'year_number' => 2027, 'status' => 'preparation']);
            $db->table('gestion_courses')->insert(['course_key' => $course, 'academic_year_key' => $year, 'name' => 'Curso de prueba']);
            $db->table('gestion_courses')->insert(['course_key' => (string) Str::ulid(), 'academic_year_key' => $year, 'name' => 'Curso inactivo', 'status' => 'inactive']);
            $foreignCourse = (string) Str::ulid();
            $db->table('gestion_courses')->insert(['course_key' => $foreignCourse, 'academic_year_key' => (string) Str::ulid(), 'name' => 'Curso de otro año']);
            $db->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $key, 'academic_year_key' => $year, 'course_key' => $course, 'status' => 'pending', 'student_key' => 'previous-match']);
            $contactProfile = ['declared_nationality' => 'Chilena', 'address_line' => 'Domicilio', 'education_level' => 'Media Completa', 'occupation' => 'Oficio', 'work_schedule' => 'Diurna'];
            $payload = ['given_names' => 'Estudiante', 'paternal_surname' => 'Ejemplo', 'maternal_surname' => 'Prueba', 'document_type' => 'passport', 'document_number' => 'TEST-123', 'birth_date' => '2015-01-01', 'address_line' => 'Domicilio', 'region_code' => '08', 'commune_code' => '08101', 'profile' => ['declared_sex' => 'F', 'declared_nationality' => 'Chilena', 'lives_with' => 'Madre', 'previous_school' => 'Colegio', 'sibling_count' => 0, 'is_new_student' => true], 'existing_student_key' => 'previous-match', 'existing_student_review' => 'previous-review', 'guardians' => [['given_names' => 'Apoderado', 'document_number' => '11111111-1', 'relationship_label' => 'Madre', 'phone' => '555111', 'profile' => $contactProfile, 'is_primary_contact' => true], ['given_names' => 'Suplente', 'document_number' => '12345678-5', 'relationship_label' => 'Padre', 'phone' => '555222', 'is_primary_contact' => false, 'is_alternate_contact' => true, 'is_emergency_contact' => false, 'source_note' => 'conservar', 'profile' => [...$contactProfile, 'source_extra' => 'conservar']]]];
            $healthSecret = base64_encode(random_bytes(32));
            config(['enrollment-health.key_version' => 'h1', 'enrollment-health.keys' => ['h1' => $healthSecret]]);
            $hidden = (new HealthRecordCipher(['h1' => $healthSecret]))->encrypt(['support_need_status' => 'yes', 'support_notes' => 'Dato que se conserva', 'pie_reported' => 'yes'], $school->uuid, $key, $key, 'h1', 'pre_enrollment_health');
            $payload['_sensitive_health'] = ['ciphertext' => base64_encode($hidden['ciphertext']), 'sha256' => $hidden['sha256'], 'key_version' => $hidden['key_version']];
            $sealed = (new PreEnrollmentCipher(['v1' => $secret]))->encrypt($payload, $school->uuid, $key, 1, 'v1');
            $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $key, 'revision_number' => 1, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => 'v1', 'recorded_by_platform_user_uuid' => $admin->uuid, 'recorded_at' => now()]);
            $db->table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account', 'platform_user_uuid' => $guardian->uuid, 'status' => 'active']);
            $db->table('gestion_pre_guardian_links')->insert(['pre_guardian_link_key' => (string) Str::ulid(), 'pre_enrollment_key' => $key, 'revision_number' => 1, 'guardian_account_link_key' => 'account', 'status' => 'active', 'linked_by_platform_user_uuid' => $admin->uuid, 'linked_at' => now()]);
            $id = DB::table('school_databases')->insertGetId(['school_id' => $school->id, 'purpose' => 'gestion', 'connection_key' => $connection, 'database_name' => $file, 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()]);
            SchoolDatabaseCredential::create(['school_database_id' => $id, 'connection_configuration' => ['driver' => 'sqlite', 'host' => 'localhost', 'port' => 3306, 'username' => 'test', 'password' => 'test']]);
            $base = "/api/v1/catalog/schools/{$school->uuid}";
            $this->actingAs($admin)->putJson($base.'/pre-enrollment/family-access', ['academic_year_key' => $year, 'enabled' => true])->assertOk();
            $this->getJson($base.'/pre-enrollment/dashboard?academic_year_key='.$year)->assertOk()->assertJsonPath('data.sex_counts.female', 1)->assertJsonPath('data.sex_counts.male', 0)->assertJsonPath('data.sex_counts.other', 0)->assertJsonMissing(['given_names' => 'Estudiante']);
            $adminKey = (string) Str::ulid();
            $adminPayload = (new PreEnrollmentCipher(['v1' => $secret]))->encrypt(['given_names' => 'Prueba', 'guardians' => []], $school->uuid, $adminKey, 1, 'v1');
            $db->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $adminKey, 'academic_year_key' => $year, 'course_key' => $course, 'status' => 'pending']);
            $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $adminKey, 'revision_number' => 1, 'payload_ciphertext' => $adminPayload['ciphertext'], 'payload_sha256' => $adminPayload['sha256'], 'encryption_key_version' => 'v1', 'recorded_by_platform_user_uuid' => $admin->uuid, 'recorded_at' => now()]);
            $db->table('gestion_pre_guardian_links')->insert(['pre_guardian_link_key' => (string) Str::ulid(), 'pre_enrollment_key' => $adminKey, 'revision_number' => 1, 'guardian_account_link_key' => 'account', 'status' => 'active', 'linked_by_platform_user_uuid' => $admin->uuid, 'linked_at' => now()]);
            $editPath = $base.'/pre-enrollment/'.$adminKey.'/edit';
            $db->table('gestion_pre_enrollment_family_access')->where('academic_year_key', $year)->update(['is_enabled' => false]);
            $this->actingAs($guardian)->getJson($editPath.'?academic_year_key='.$year)->assertForbidden();
            $this->actingAs($guardian)->putJson($editPath, ['academic_year_key' => $year, 'revision_number' => 1, 'changes' => []])->assertForbidden();
            $this->actingAs($admin)->getJson($editPath.'?academic_year_key='.$year)->assertOk()->assertJsonPath('data.record.given_names', 'Prueba');
            $this->putJson($editPath, ['academic_year_key' => $year, 'revision_number' => 1, 'changes' => ['guardian_contact' => ['given_names' => 'Contacto']]])->assertOk()->assertJsonPath('data.revision_number', 2);
            $this->putJson($editPath, ['academic_year_key' => $year, 'revision_number' => 1, 'changes' => []])->assertUnprocessable();
            $this->getJson($editPath.'?academic_year_key='.$year)->assertOk()->assertJsonPath('data.record.guardian_contact.given_names', 'Contacto');
            $this->assertTrue($db->table('gestion_audit_events')->where('action', 'pre_enrollment.admin_draft_saved')->where('actor_platform_user_uuid', $admin->uuid)->exists());
            $db->table('gestion_pre_enrollment_family_access')->where('academic_year_key', $year)->update(['is_enabled' => true]);
            $this->actingAs($guardian)->getJson($base.'/family/pre-enrollments/'.$adminKey)->assertOk()->assertJsonPath('data.revision_number', 2)->assertJsonPath('data.record.guardian_contact.given_names', 'Contacto');
            config(['enrollment-health.enabled_schools' => [$school->uuid]]);
            $existingHealth = $base.'/pre-enrollment/'.$key.'/sensitive/health';
            $this->actingAs($admin)->putJson($existingHealth, ['academic_year_key' => $year, 'revision_number' => 1, 'data' => ['allergies' => 'Prueba']])->assertOk()->assertJsonPath('data.revision_number', 2);
            $this->getJson($existingHealth.'?academic_year_key='.$year)->assertOk()->assertJsonPath('data.data.support_notes', 'Dato que se conserva')->assertJsonPath('data.data.allergies', 'Prueba');
            $sensitivePath = $base.'/pre-enrollment/'.$adminKey.'/sensitive/health';
            $this->actingAs($admin)->putJson($sensitivePath, ['academic_year_key' => $year, 'revision_number' => 2, 'data' => ['allergies' => 'Dato sintético']])->assertOk()->assertJsonPath('data.revision_number', 3);
            $this->getJson($sensitivePath.'?academic_year_key='.$year)->assertOk()->assertJsonPath('data.data.allergies', 'Dato sintético');
            $this->actingAs($guardian)->getJson($base.'/family/pre-enrollments/'.$adminKey)->assertOk()->assertJsonPath('data.revision_number', 3);
            $otherKey = (string) Str::ulid();
            $blank = (new PreEnrollmentCipher(['v1' => $secret]))->encrypt(['given_names' => 'Estudiante sin vínculo', 'guardians' => []], $school->uuid, $otherKey, 1, 'v1');
            $db->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $otherKey, 'academic_year_key' => $year, 'course_key' => $course, 'status' => 'pending']);
            $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $otherKey, 'revision_number' => 1, 'payload_ciphertext' => $blank['ciphertext'], 'payload_sha256' => $blank['sha256'], 'encryption_key_version' => 'v1', 'recorded_by_platform_user_uuid' => $admin->uuid, 'recorded_at' => now()]);
            $this->actingAs($admin)->putJson($base.'/pre-enrollment/'.$otherKey.'/edit', ['academic_year_key' => $year, 'revision_number' => 1, 'changes' => ['guardian_contact' => ['given_names' => 'Contacto sin cuenta']]])->assertOk()->assertJsonPath('data.revision_number', 2);
            self::assertSame(0, $db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $otherKey)->count());
            $this->getJson($base.'/pre-enrollment/'.$otherKey.'/edit?academic_year_key='.$year)->assertOk()->assertJsonPath('data.record.guardian_contact.given_names', 'Contacto sin cuenta');
            $this->putJson($base.'/pre-enrollment/'.$otherKey.'/edit', ['academic_year_key' => (string) Str::ulid(), 'revision_number' => 2, 'changes' => []])->assertNotFound();
            $oldLink = $db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $adminKey)->where('revision_number', 3)->where('status', 'active')->first();
            $originalTime = '2026-12-01 12:00:00';
            $db->table('gestion_pre_enrollment_confirmations')->insert(['pre_confirmation_key' => (string) Str::ulid(), 'pre_enrollment_key' => $adminKey, 'revision_number' => 3, 'guardian_account_link_key' => 'account', 'student_guardian_key' => null, 'pre_guardian_link_key' => $oldLink->pre_guardian_link_key, 'confirmed_by_platform_user_uuid' => $guardian->uuid, 'confirmed_at' => $originalTime]);
            $this->actingAs($guardian)->getJson($base.'/family/pre-enrollments/'.$adminKey)->assertNotFound();
            $this->getJson($editPath.'?academic_year_key='.$year)->assertForbidden();
            $this->actingAs($admin)->getJson($editPath.'?academic_year_key='.$year)->assertOk()->assertJsonPath('data.revision_number', 3);
            $this->putJson($editPath, ['academic_year_key' => $year, 'revision_number' => 3, 'changes' => ['guardian_contact' => ['given_names' => 'Contacto corregido']]])->assertOk()->assertJsonPath('data.revision_number', 4);
            $this->putJson($editPath, ['academic_year_key' => $year, 'revision_number' => 3, 'changes' => []])->assertUnprocessable();
            $this->getJson($editPath.'?academic_year_key='.$year)->assertOk()->assertJsonPath('data.record.guardian_contact.given_names', 'Contacto corregido');
            $original = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $adminKey)->where('revision_number', 3)->first();
            $current = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $adminKey)->where('revision_number', 4)->first();
            self::assertSame($guardian->uuid, $original->confirmed_by_platform_user_uuid);
            self::assertSame($originalTime, $original->confirmed_at);
            self::assertSame($admin->uuid, $current->confirmed_by_platform_user_uuid);
            self::assertNull($current->guardian_account_link_key);
            self::assertTrue($db->table('gestion_audit_events')->where('action', 'pre_enrollment.admin_confirmed_revision_edited')->where('actor_platform_user_uuid', $admin->uuid)->exists());
            $this->putJson($sensitivePath, ['academic_year_key' => $year, 'revision_number' => 4, 'data' => ['allergies' => 'Corregido']])->assertOk()->assertJsonPath('data.revision_number', 5);
            self::assertTrue($db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $adminKey)->where('revision_number', 5)->exists());
            $this->actingAs($guardian)->getJson($base.'/family/pre-enrollments/'.$adminKey)->assertNotFound();
            $this->actingAs($admin)->getJson($base.'/pre-enrollment/dashboard?academic_year_key='.$year)->assertOk()->assertJsonPath('data.confirmed.0.total', 1);
            $db->table('gestion_pre_enrollment_confirmations')->insert(['pre_confirmation_key' => (string) Str::ulid(), 'pre_enrollment_key' => $otherKey, 'revision_number' => 2, 'guardian_account_link_key' => null, 'student_guardian_key' => null, 'pre_guardian_link_key' => null, 'confirmed_by_platform_user_uuid' => $admin->uuid, 'confirmed_at' => now()]);
            $this->putJson($base.'/pre-enrollment/'.$otherKey.'/edit', ['academic_year_key' => $year, 'revision_number' => 2, 'changes' => ['guardian_contact' => ['given_names' => 'Contacto corregido']]])->assertOk()->assertJsonPath('data.revision_number', 3);
            self::assertSame(2, $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $otherKey)->count());
            self::assertSame(0, $db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $otherKey)->count());
            $db->table('gestion_people')->insert(['person_key' => 'person-1', 'given_names' => 'Apoderado anterior', 'document_type' => 'rut', 'document_number' => '11111111-1']);
            $db->table('gestion_guardians')->insert(['guardian_key' => 'guardian-1', 'person_key' => 'person-1']);
            $db->table('gestion_guardian_account_links')->where('guardian_account_link_key', 'account')->update(['guardian_key' => 'guardian-1']);
            $this->putJson($editPath, ['academic_year_key' => $year, 'revision_number' => 5, 'changes' => ['guardian_contact' => ['given_names' => 'Nombre corregido', 'document_number' => '12345678-5', 'phone' => '555333']]])->assertOk()->assertJsonPath('data.revision_number', 6);
            self::assertSame('Nombre corregido', $db->table('gestion_people')->where('person_key', 'person-1')->value('given_names'));
            self::assertSame('12345678-5', $db->table('gestion_people')->where('person_key', 'person-1')->value('document_number'));
            self::assertSame('555333', $db->table('gestion_people')->where('person_key', 'person-1')->value('phone'));
            self::assertSame($guardian->uuid, $db->table('gestion_guardian_account_links')->where('guardian_account_link_key', 'account')->value('platform_user_uuid'));
            $candidateBefore = $this->getJson($base.'/pre-enrollment/guardian-candidates?academic_year_key='.$year)->assertOk()->json('data');
            self::assertTrue(collect($candidateBefore['incomplete'])->contains(fn ($entry) => $entry['student']['pre_enrollment_key'] === $otherKey && $entry['student']['guardian_link_status'] === 'unlinked'));
            $this->putJson($base.'/pre-enrollment/'.$otherKey.'/edit', ['academic_year_key' => $year, 'revision_number' => 3, 'changes' => ['guardian_contact' => ['given_names' => 'Titular corregido', 'document_number' => '12.345.678-5']]])->assertOk()->assertJsonPath('data.revision_number', 4);
            $candidateAfter = $this->getJson($base.'/pre-enrollment/guardian-candidates?academic_year_key='.$year)->assertOk()->json('data');
            $students = collect($candidateAfter['candidates'])->flatMap(fn ($group) => $group['students']);
            self::assertTrue($students->contains(fn ($student) => $student['pre_enrollment_key'] === $otherKey && $student['guardian_name'] === 'Titular corregido' && $student['guardian_link_status'] === 'unlinked'));
            self::assertSame(0, $db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $otherKey)->count());
        } finally {
            Carbon::setTestNow();
            DB::purge('school_'.$school->id.'_gestion');
            DB::purge($connection);
            if (is_string($file) && is_file($file)) {
                unlink($file);
            }
        }
    }
}
