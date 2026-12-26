<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\CatalogTestCase;

/** Opt-in test: only use the disposable, locally provisioned synthetic database. */
class EnrollmentMariaDbTest extends CatalogTestCase
{
    public function test_enrollment_works_against_the_imported_mariadb_schema(): void
    {
        if (getenv('MATEO_TEST_MARIADB') !== '1') {
            $this->markTestSkipped('Requires the isolated synthetic MariaDB database.');
        }

        $expectedSocket = dirname(base_path()).'/.experiments/mariadb/test.sock';
        self::assertSame($expectedSocket, ini_get('pdo_mysql.default_socket'));
        self::assertFileExists($expectedSocket);

        $this->travelTo(now('America/Santiago')->setDate(2026, 11, 25)->setTime(12, 0));
        config(['school-databases.allowed_drivers' => ['mysql'], 'school-databases.allowed_hosts' => ['localhost']]);
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $connection = ['driver' => 'mysql', 'host' => 'localhost', 'port' => 3306, 'database' => 'mateo_test_gestion', 'username' => get_current_user(), 'password' => 'local-test', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => ''];
        config(['database.connections.synthetic_mariadb' => $connection]);
        $db = DB::connection('synthetic_mariadb');
        self::assertSame('mateo_test_gestion', $db->getDatabaseName());
        self::assertSame(0, $db->table('gestion_installations')->count(), 'Use a newly created, empty synthetic database.');
        $db->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid, 'schema_version' => 'local-test']);
        $id = DB::table('school_databases')->insertGetId(['school_id' => $school->id, 'purpose' => 'gestion', 'connection_key' => 'synthetic-test', 'database_name' => 'mateo_test_gestion', 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()]);
        SchoolDatabaseCredential::query()->create(['school_database_id' => $id, 'connection_configuration' => ['driver' => 'mysql', 'host' => 'localhost', 'port' => 3306, 'username' => get_current_user(), 'password' => 'local-test']]);
        $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $admin->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'school_admin', 'granted_at' => now()]);
        $module = DB::table('platform_modules')->insertGetId(['module_key' => 'enrollment', 'name' => 'Matrícula', 'category' => 'academic', 'description' => 'Prueba', 'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'enrollment', 'platform_module_id' => $module, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        $establishment = (string) Str::ulid();
        $year = (string) Str::ulid();
        $course = (string) Str::ulid();
        $db->table('gestion_establishments')->insert(['establishment_key' => $establishment, 'official_name' => 'Colegio sintético', 'rbd' => '12345']);
        $db->table('gestion_academic_years')->insert(['academic_year_key' => $year, 'establishment_key' => $establishment, 'year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-20']);
        $db->table('gestion_courses')->insert(['course_key' => $course, 'academic_year_key' => $year, 'name' => '1 A', 'capacity' => 1]);
        $url = "/api/v1/catalog/schools/{$school->uuid}/enrollment";
        $previewRow = ['source_id' => 'legacy-1', 'given_names' => 'Persona sintética', 'document_type' => 'passport', 'document_number' => 'IMPORT-TEST-1', 'course_key' => $course, 'enrolled_on' => '2026-11-25', 'started_on' => '2027-03-01', 'source_status' => 'active'];
        $this->actingAs($admin)->postJson($url.'/import/preview', ['academic_year_key' => $year, 'rows' => [$previewRow, $previewRow]])->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.requires_review', 1)->assertJsonPath('data.writes_performed', false);
        $student = $this->actingAs($admin)->postJson($url.'/students', ['given_names' => 'Ana Prueba', 'first_given_name' => 'Ana', 'other_given_names' => 'Prueba', 'document_type' => 'rut', 'document_number' => '12.345.678-5'])->assertCreated()->json('data.student_key');
        $this->putJson($url.'/students/'.$student, ['given_names' => 'Ana Prueba', 'address' => ['line' => 'Calle sintética 123', 'commune_code' => 'TEST']])->assertOk();
        $guardian = $this->postJson($url.'/people', ['given_names' => 'Tutor Prueba', 'document_type' => 'passport', 'document_number' => 'SYNTHETIC-01'])->assertCreated()->json('data.person_key');
        $this->postJson($url.'/students/'.$student.'/guardians', ['person_key' => $guardian, 'relationship_label' => 'Tutor', 'effective_from' => '2026-11-25', 'is_primary_contact' => true, 'is_alternate_contact' => true, 'is_emergency_contact' => true, 'profile' => ['declared_nationality' => 'Declarada', 'occupation' => 'Profesión de prueba']])->assertCreated();
        $payload = ['student_key' => $student, 'academic_year_key' => $year, 'course_key' => $course, 'enrolled_on' => '2026-11-25', 'started_on' => '2027-03-01', 'enrollment_kind_code' => 'provisional'];
        $enrollment = $this->postJson($url, $payload)->assertCreated()->json('data.enrollment_key');
        $this->getJson($url.'/records/'.$enrollment)->assertOk()->assertJsonCount(1, 'data.guardians')->assertJsonPath('data.guardians.0.is_alternate_contact', 1)->assertJsonPath('data.guardians.0.is_emergency_contact', 1)->assertJsonPath('data.guardians.0.profile.occupation', 'Profesión de prueba');
        $this->postJson($url.'/records/'.$enrollment.'/documents/enrollment')->assertOk()->assertJsonPath('data.guardians.0.is_emergency_contact', 1);
        $this->postJson($url, $payload)->assertUnprocessable();
        $earlyCourse = (string) Str::ulid();
        $db->table('gestion_courses')->insert(['course_key' => $earlyCourse, 'academic_year_key' => $year, 'name' => '1 anticipado', 'capacity' => 1]);
        $early = $this->postJson($url.'/register', ['given_names' => 'Registro anticipado', 'academic_year_key' => $year, 'course_key' => $earlyCourse, 'enrolled_on' => '2026-11-25', 'started_on' => '2026-11-25', 'enrollment_kind_code' => 'definitive'])->assertCreated()->json('data.enrollment_key');
        self::assertSame('2026-11-25', $db->table('gestion_enrollments')->where('enrollment_key', $early)->value('started_on'));
        self::assertSame(1, $db->table('gestion_enrollment_course_periods')->where('enrollment_key', $enrollment)->count());
        self::assertSame(1, $db->table('gestion_enrollment_status_events')->where('enrollment_key', $enrollment)->count());
        $this->travelTo(now('America/Santiago')->setDate(2027, 4, 1)->setTime(12, 0));
        $this->postJson($url.'/records/'.$enrollment.'/documents/regular-student')->assertOk();
        $link = $db->table('gestion_student_guardians')->value('student_guardian_key');
        $guardianUrl = $url.'/students/'.$student.'/guardians/'.$link;
        $newLink = $this->postJson($guardianUrl.'/change', ['effective_on' => '2027-04-01', 'relationship_label' => 'Tutor', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => true])->assertOk()->json('data.student_guardian_key');
        self::assertSame('Profesión de prueba', $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $newLink)->value('occupation'));
        self::assertSame('2027-03-31', $db->table('gestion_student_guardians')->where('student_guardian_key', $link)->value('effective_until'));
        $this->postJson($url.'/records/'.$enrollment.'/withdraw', ['effective_on' => '2027-04-01', 'reason' => 'Cambio de colegio'])->assertOk();
        $this->travelTo(now('America/Santiago')->setDate(2027, 4, 2)->setTime(12, 0));
        $this->postJson($url.'/students/'.$student.'/guardians/'.$newLink.'/end', ['effective_on' => '2027-04-02'])->assertOk();
        $this->postJson($url.'/records/'.$enrollment.'/reinstate', ['effective_on' => '2027-04-02', 'course_key' => $course])->assertOk();
        $nextCourse = (string) Str::ulid();
        $db->table('gestion_courses')->insert(['course_key' => $nextCourse, 'academic_year_key' => $year, 'name' => '1 B', 'capacity' => 1]);
        $this->travelTo(now('America/Santiago')->setDate(2027, 4, 3)->setTime(12, 0));
        $this->postJson($url.'/records/'.$enrollment.'/change-course', ['effective_on' => '2027-04-03', 'course_key' => $nextCourse])->assertOk();
        $importCourse = (string) Str::ulid();
        $db->table('gestion_courses')->insert(['course_key' => $importCourse, 'academic_year_key' => $year, 'name' => '1 C', 'capacity' => 1]);
        $importPayload = ['academic_year_key' => $year, 'enrollment_kind_code' => 'definitive', 'rows' => [[...$previewRow, 'course_key' => $importCourse]]];
        $this->postJson($url.'/import', $importPayload)->assertCreated()->assertJsonPath('data.imported', 1);
        $this->postJson($url.'/import', $importPayload)->assertUnprocessable();
        self::assertSame(1, $db->table('gestion_enrollment_import_items')->count());
        $registeredCourse = (string) Str::ulid();
        $db->table('gestion_courses')->insert(['course_key' => $registeredCourse, 'academic_year_key' => $year, 'name' => '1 D', 'capacity' => 1]);
        $registration = ['given_names' => 'Estudiante Sintético', 'document_type' => 'passport', 'document_number' => 'TEST-NEW', 'academic_year_key' => $year, 'course_key' => $registeredCourse, 'enrolled_on' => '2027-04-01', 'started_on' => '2027-04-01', 'enrollment_kind_code' => 'definitive', 'profile' => ['declared_nationality' => 'Declarada', 'sibling_count' => 0, 'is_new_student' => false]];
        $newEnrollment = $this->postJson($url.'/register', $registration)->assertCreated()->json('data.enrollment_key');
        $this->getJson($url.'/records/'.$newEnrollment)->assertOk()->assertJsonPath('data.profile.declared_nationality', 'Declarada');
        self::assertSame('Declarada', $db->table('gestion_enrollment_profiles')->where('enrollment_key', $newEnrollment)->value('declared_nationality'));
    }
}
