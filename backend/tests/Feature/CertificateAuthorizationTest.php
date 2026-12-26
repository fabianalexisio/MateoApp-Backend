<?php

namespace Tests\Feature;

use App\Enrollment\PreEnrollmentCipher;
use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\CatalogTestCase;

class CertificateAuthorizationTest extends CatalogTestCase
{
    public function test_guardians_only_see_and_request_linked_students_and_admin_sees_the_course(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $school = School::factory()->create(['status' => 'active', 'rbd' => '123']);
        Storage::fake('local');
        Schema::create('school_institutional_logos', fn (Blueprint $t) => [$t->id(), $t->foreignId('school_id'), $t->string('storage_path')]);
        Schema::create('school_institutional_roles', fn (Blueprint $t) => [$t->id(), $t->foreignId('school_id'), $t->string('role_key')]);
        Schema::create('school_institutional_role_revisions', fn (Blueprint $t) => [$t->id(), $t->foreignId('school_id'), $t->foreignId('role_id'), $t->integer('revision_number'), $t->string('role_title'), $t->string('person_name')->nullable(), $t->boolean('is_active'), $t->integer('signature_asset_id')->nullable(), $t->integer('stamp_asset_id')->nullable()]);
        Schema::create('school_institutional_role_assets', fn (Blueprint $t) => [$t->id(), $t->foreignId('school_id'), $t->foreignId('role_id'), $t->string('kind'), $t->string('storage_path')]);
        DB::table('school_institutional_profiles')->insert(['school_id' => $school->id, 'commune' => 'Comuna']);
        $fileImage = UploadedFile::fake()->image('synthetic.png');
        $image = file_get_contents($fileImage->getRealPath());
        Storage::disk('local')->put('logo.png', $image);
        Storage::disk('local')->put('signature.png', $image);
        Storage::disk('local')->put('stamp.png', $image);
        DB::table('school_institutional_logos')->insert(['school_id' => $school->id, 'storage_path' => 'logo.png']);
        $role = DB::table('school_institutional_roles')->insertGetId(['school_id' => $school->id, 'role_key' => 'direction']);
        $signature = DB::table('school_institutional_role_assets')->insertGetId(['school_id' => $school->id, 'role_id' => $role, 'kind' => 'signature', 'storage_path' => 'signature.png']);
        $stamp = DB::table('school_institutional_role_assets')->insertGetId(['school_id' => $school->id, 'role_id' => $role, 'kind' => 'stamp', 'storage_path' => 'stamp.png']);
        DB::table('school_institutional_role_revisions')->insert(['school_id' => $school->id, 'role_id' => $role, 'revision_number' => 1, 'role_title' => 'Directora', 'person_name' => 'Nombre de prueba', 'is_active' => true, 'signature_asset_id' => $signature, 'stamp_asset_id' => $stamp]);
        $parent = User::factory()->create()->refresh();
        $other = User::factory()->create()->refresh();
        $admin = User::factory()->create()->refresh();
        foreach ([[$parent, 'guardian'], [$other, 'guardian'], [$admin, 'school_admin']] as [$user, $role]) {
            $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $user->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => $role, 'granted_at' => now()]);
        }
        $module = DB::table('platform_modules')->insertGetId(['module_key' => 'documents', 'name' => 'Documentos', 'category' => 'academic', 'description' => 'Prueba', 'current_version' => '1', 'status' => 'experimental', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'documents', 'platform_module_id' => $module, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        $file = storage_path('app/certificate-test-'.Str::random(12).'.sqlite');
        touch($file);
        $connection = 'certificate_school_test';
        config(['database.connections.'.$connection => ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''], 'school-databases.allowed_drivers' => ['sqlite'], 'school-databases.allowed_hosts' => ['localhost']]);
        try {
            $schema = Schema::connection($connection);
            $schema->create('gestion_installations', fn (Blueprint $t) => [$t->integer('installation_id'), $t->string('school_uuid'), $t->string('timezone')]);
            $schema->create('gestion_students', fn (Blueprint $t) => [$t->string('student_key'), $t->string('person_key')]);
            $schema->create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('given_names'), $t->string('paternal_surname'), $t->string('maternal_surname')->nullable(), $t->string('document_number')]);
            $schema->create('gestion_academic_years', fn (Blueprint $t) => [$t->string('academic_year_key'), $t->integer('year_number')]);
            $schema->create('gestion_courses', fn (Blueprint $t) => [$t->string('course_key'), $t->string('academic_year_key'), $t->string('name'), $t->string('education_level_code')->nullable()]);
            $schema->create('gestion_enrollments', fn (Blueprint $t) => [$t->string('enrollment_key'), $t->string('student_key'), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status'), $t->date('enrolled_on')->nullable()]);
            $schema->create('gestion_enrollment_profiles', fn (Blueprint $t) => [$t->string('enrollment_key'), $t->string('declared_sex')->nullable()]);
            $schema->create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_account_link_key'), $t->string('guardian_key'), $t->string('platform_user_uuid'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
            $schema->create('gestion_student_guardians', fn (Blueprint $t) => [$t->string('student_key'), $t->string('guardian_key'), $t->date('effective_from'), $t->date('effective_until')->nullable()]);
            $schema->create('gestion_pre_enrollments', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->string('student_key')->nullable(), $t->string('academic_year_key'), $t->string('course_key'), $t->string('status')]);
            $schema->create('gestion_pre_enrollment_revisions', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->binary('payload_ciphertext'), $t->string('payload_sha256'), $t->string('encryption_key_version')]);
            $schema->create('gestion_pre_enrollment_confirmations', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number')]);
            $schema->create('gestion_pre_guardian_links', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->string('guardian_account_link_key'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
            $schema->create('gestion_audit_events', fn (Blueprint $t) => [$t->string('audit_event_key'), $t->string('actor_platform_user_uuid'), $t->string('actor_staff_key')->nullable(), $t->string('action'), $t->string('target_type'), $t->string('target_key'), $t->text('metadata_json')->nullable(), $t->string('ip_address')->nullable(), $t->timestamp('occurred_at')]);
            $db = DB::connection($connection);
            $db->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid, 'timezone' => 'America/Santiago']);
            $year = (string) Str::ulid();
            $course = (string) Str::ulid();
            $db->table('gestion_academic_years')->insert(['academic_year_key' => $year, 'year_number' => 2026]);
            $db->table('gestion_courses')->insert(['course_key' => $course, 'academic_year_key' => $year, 'name' => '1 Básico', 'education_level_code' => 'basica']);
            $children = [(string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()];
            foreach ($children as $i => $key) {
                $db->table('gestion_students')->insert(['student_key' => $key, 'person_key' => 'p'.$i]);
                $db->table('gestion_people')->insert(['person_key' => 'p'.$i, 'given_names' => 'Hijo '.($i + 1), 'paternal_surname' => 'Prueba', 'document_number' => 'TEST-'.$i]);
                $enrollment = (string) Str::ulid();
                $db->table('gestion_enrollments')->insert(['enrollment_key' => $enrollment, 'student_key' => $key, 'academic_year_key' => $year, 'course_key' => $course, 'status' => 'active', 'enrolled_on' => '2026-03-01']);
                $db->table('gestion_enrollment_profiles')->insert(['enrollment_key' => $enrollment, 'declared_sex' => 'F']);
                if ($i < 2) {
                    $db->table('gestion_student_guardians')->insert(['student_key' => $key, 'guardian_key' => 'g', 'effective_from' => '2026-01-01']);
                }
            }
            $db->table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'a', 'guardian_key' => 'g', 'platform_user_uuid' => $parent->uuid, 'status' => 'active']);
            $id = DB::table('school_databases')->insertGetId(['school_id' => $school->id, 'purpose' => 'gestion', 'connection_key' => $connection, 'database_name' => $file, 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()]);
            SchoolDatabaseCredential::create(['school_database_id' => $id, 'connection_configuration' => ['driver' => 'sqlite', 'host' => 'localhost', 'port' => 3306, 'username' => 'test', 'password' => 'test']]);
            $url = "/api/v1/catalog/schools/{$school->uuid}/documents/regular-student";
            $this->actingAs($parent)->getJson('/api/v1/catalog/me/schools')->assertOk()->assertJsonPath('data.0.modules.0.key', 'documents');
            $this->actingAs($parent)->getJson($url)->assertOk()->assertJsonCount(2, 'data.students')->assertJsonPath('data.students.0.declared_sex', 'F')->assertJsonPath('data.students.0.document_number', 'TEST-0');
            $this->postJson($url, ['kind' => 'student', 'key' => $children[0]])->assertOk()->assertHeader('Content-Type', 'application/pdf');
            self::assertSame(1, $db->table('gestion_audit_events')->where('action', 'documents.regular_student_issued')->count());
            $this->postJson($url, ['kind' => 'student', 'key' => $children[2]])->assertNotFound();
            $yearNext = (string) Str::ulid();
            $courseNext = (string) Str::ulid();
            $preKey = (string) Str::ulid();
            $secret = base64_encode(random_bytes(32));
            config(['pre-enrollment.keys' => ['v1' => $secret]]);
            $sealed = (new PreEnrollmentCipher(['v1' => $secret]))->encrypt(['given_names' => 'Nuevo', 'paternal_surname' => 'Estudiante', 'document_number' => 'TEST-NEW'], $school->uuid, $preKey, 1, 'v1');
            $db->table('gestion_academic_years')->insert(['academic_year_key' => $yearNext, 'year_number' => 2027]);
            $db->table('gestion_courses')->insert(['course_key' => $courseNext, 'academic_year_key' => $yearNext, 'name' => 'Kínder']);
            $db->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $preKey, 'academic_year_key' => $yearNext, 'course_key' => $courseNext, 'status' => 'pending']);
            $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $preKey, 'revision_number' => 1, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => 'v1']);
            $db->table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => $preKey, 'revision_number' => 1]);
            $db->table('gestion_pre_guardian_links')->insert(['pre_enrollment_key' => $preKey, 'revision_number' => 1, 'guardian_account_link_key' => 'a', 'status' => 'active']);
            foreach ([$children[0], $children[2]] as $student) {
                $db->table('gestion_enrollments')->insert(['enrollment_key' => (string) Str::ulid(), 'student_key' => $student, 'academic_year_key' => $yearNext, 'course_key' => $courseNext, 'status' => 'active', 'enrolled_on' => '2026-12-10']);
            }
            $this->getJson($url)->assertOk()->assertJsonCount(3, 'data.students');
            $this->postJson($url, ['kind' => 'pre', 'key' => $preKey])->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->actingAs($other)->getJson($url)->assertOk()->assertJsonCount(0, 'data.students');
            $this->postJson($url, ['kind' => 'pre', 'key' => $preKey])->assertNotFound();
            $this->actingAs($admin)->getJson($url.'?year_key='.$year.'&course_key='.$course)->assertOk()->assertJsonCount(3, 'data.students')->assertJsonPath('data.courses.0.education_level_code', 'basica');
            $this->getJson($url.'?year_key='.$yearNext.'&course_key='.$courseNext)->assertOk()->assertJsonCount(3, 'data.students')
                ->assertJsonFragment(['kind' => 'student', 'key' => $children[0]])
                ->assertJsonFragment(['kind' => 'student', 'key' => $children[2]])
                ->assertJsonFragment(['kind' => 'pre', 'key' => $preKey]);
            $this->postJson($url, ['kind' => 'student', 'key' => $children[2]])->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $preKey)->update(['status' => 'formalized', 'student_key' => $children[0]]);
            $this->getJson($url.'?year_key='.$yearNext.'&course_key='.$courseNext)->assertOk()->assertJsonCount(2, 'data.students');
            $this->actingAs($parent)->getJson($url)->assertOk()->assertJsonCount(2, 'data.students');
            $this->postJson($url, ['kind' => 'student', 'key' => $children[0]])->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->postJson($url, ['kind' => 'student', 'key' => $children[2]])->assertNotFound();
            $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $preKey)->update(['status' => 'pending', 'student_key' => null]);
            $this->actingAs($admin);
            $listsUrl = "/api/v1/catalog/schools/{$school->uuid}/documents/course-lists";
            $this->getJson($listsUrl.'?year_key='.$year)->assertOk()->assertJsonCount(1, 'data.courses');
            $this->postJson($listsUrl, ['year_key' => $year, 'course_key' => $course])->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename="Lista1Basico.pdf"');
            self::assertSame(1, $db->table('gestion_audit_events')->where('action', 'documents.course_list_issued')->count());
            $db->table('gestion_enrollments')->where('student_key', $children[2])->update(['status' => 'withdrawn']);
            $listPdf = $this->postJson($listsUrl, ['year_key' => $year, 'course_key' => $course])->assertOk()->getContent();
            preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $listPdf, $streams);
            $listText = implode('', array_map(fn ($stream) => @gzuncompress($stream) ?: '', $streams[1]));
            self::assertStringContainsString('Total estudiantes: 2', $listText);
            self::assertStringNotContainsString('TEST-2', $listText);
            $db->table('gestion_enrollments')->where('student_key', $children[2])->update(['status' => 'active']);
            $this->postJson($listsUrl, ['year_key' => $year, 'course_key' => $courseNext])->assertNotFound();
            $anotherSchool = School::factory()->create(['status' => 'active']);
            $this->postJson("/api/v1/catalog/schools/{$anotherSchool->uuid}/documents/course-lists", ['year_key' => $year, 'course_key' => $course])->assertForbidden();
            $this->actingAs($parent)->getJson($listsUrl)->assertForbidden();
            $this->postJson($listsUrl, ['year_key' => $year, 'course_key' => $course])->assertForbidden();
            $this->actingAs($admin);
            $db->table('gestion_installations')->where('installation_id', 1)->update(['school_uuid' => (string) Str::uuid()]);
            $this->getJson($url.'?year_key='.$year.'&course_key='.$course)->assertUnprocessable();
            $db->table('gestion_installations')->where('installation_id', 1)->update(['school_uuid' => $school->uuid]);
            $db->table('gestion_guardian_account_links')->update(['status' => 'revoked', 'revoked_at' => now()]);
            $this->actingAs($parent)->postJson($url, ['kind' => 'student', 'key' => $children[0]])->assertNotFound();
            DB::table('school_modules')->where('school_id', $school->id)->update(['is_enabled' => false]);
            $this->getJson($url)->assertForbidden();
        } finally {
            Carbon::setTestNow();
            DB::disconnect($connection);
            @unlink($file);
        }
    }
}
