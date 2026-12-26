<?php

namespace Tests\Feature;

use App\Enrollment\FamilyPreEnrollment;
use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentCourseRoster;
use App\Enrollment\PreEnrollmentGuardianCandidates;
use App\Enrollment\PreEnrollmentGuardianLinks;
use App\Enrollment\PreEnrollmentImport;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PreEnrollmentImportTest extends TestCase
{
    private PreEnrollmentImport $importer;

    private array $payload;

    private PreEnrollmentCipher $cipher;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_installations', fn (Blueprint $t) => [$t->integer('installation_id')->primary(), $t->string('timezone')->default('America/Santiago')]);
        Schema::create('gestion_academic_years', function (Blueprint $t): void {
            $t->string('academic_year_key')->primary();
            $t->integer('year_number');
            $t->string('status');
        });
        Schema::create('gestion_pre_enrollment_family_access', function (Blueprint $t): void {
            $t->string('academic_year_key')->primary();
            $t->boolean('is_enabled')->default(false);
            $t->string('updated_by_platform_user_uuid');
            $t->timestamp('updated_at');
        });
        Schema::create('gestion_courses', function (Blueprint $t): void {
            $t->string('course_key')->primary();
            $t->string('academic_year_key');
            $t->string('status');
            $t->string('name')->nullable();
            $t->string('grade_code')->nullable();
            $t->string('education_level_code')->nullable();
        });
        Schema::create('gestion_people', function (Blueprint $t): void {
            $t->string('person_key')->nullable();
            $t->string('given_names')->nullable();
            $t->string('paternal_surname')->nullable();
            $t->string('maternal_surname')->nullable();
            $t->date('birth_date')->nullable();
            $t->string('phone')->nullable();
            $t->string('document_type')->nullable();
            $t->string('document_number')->nullable();
        });
        Schema::create('gestion_students', function (Blueprint $t): void {
            $t->string('student_key');
            $t->string('person_key');
            $t->string('status');
        });
        Schema::create('gestion_guardians', function (Blueprint $t): void {
            $t->string('guardian_key');
            $t->string('person_key');
        });
        Schema::create('gestion_guardian_account_links', function (Blueprint $t): void {
            $t->string('guardian_account_link_key');
            $t->string('guardian_key');
            $t->string('platform_user_uuid');
            $t->string('status');
            $t->timestamp('revoked_at')->nullable();
        });
        Schema::create('gestion_pre_guardian_links', function (Blueprint $t): void {
            $t->string('pre_guardian_link_key')->primary();
            $t->string('pre_enrollment_key');
            $t->integer('revision_number');
            $t->string('guardian_account_link_key');
            $t->string('status');
            $t->string('linked_by_platform_user_uuid');
            $t->timestamp('linked_at');
            $t->string('revoked_by_platform_user_uuid')->nullable();
            $t->timestamp('revoked_at')->nullable();
        });
        Schema::create('gestion_pre_enrollments', function (Blueprint $t): void {
            $t->string('pre_enrollment_key')->primary();
            $t->string('academic_year_key');
            $t->string('course_key')->nullable();
            $t->string('student_key')->nullable();
            $t->string('source_system');
            $t->string('source_id');
            $t->string('source_course_label')->nullable();
            $t->date('source_enrolled_on')->nullable();
            $t->string('status');
            $t->string('formalized_enrollment_key')->nullable();
            $t->string('created_by_platform_user_uuid');
            $t->timestamps();
            $t->unique(['academic_year_key', 'source_system', 'source_id']);
        });
        Schema::create('gestion_pre_enrollment_revisions', function (Blueprint $t): void {
            $t->string('pre_enrollment_key');
            $t->integer('revision_number');
            $t->binary('payload_ciphertext');
            $t->string('payload_sha256');
            $t->string('encryption_key_version');
            $t->string('recorded_by_platform_user_uuid');
            $t->timestamp('recorded_at');
        });
        Schema::create('gestion_pre_enrollment_events', function (Blueprint $t): void {
            $t->string('pre_event_key');
            $t->string('pre_enrollment_key');
            $t->string('event_code');
            $t->string('actor_platform_user_uuid');
            $t->timestamp('occurred_at');
        });
        Schema::create('gestion_pre_enrollment_confirmations', function (Blueprint $t): void {
            $t->string('pre_confirmation_key')->nullable();
            $t->string('pre_enrollment_key');
            $t->integer('revision_number');
            $t->string('guardian_account_link_key')->nullable();
            $t->string('student_guardian_key')->nullable();
            $t->string('pre_guardian_link_key')->nullable();
            $t->string('confirmed_by_platform_user_uuid')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->unique(['pre_enrollment_key', 'revision_number']);
        });
        Schema::create('gestion_pre_guardian_reviews', function (Blueprint $t): void {
            $t->string('pre_enrollment_key');
            $t->integer('revision_number');
            $t->string('reviewed_by_platform_user_uuid');
            $t->timestamp('reviewed_at');
            $t->unique(['pre_enrollment_key', 'revision_number']);
        });
        Schema::create('gestion_audit_events', function (Blueprint $t): void {
            $t->string('audit_event_key');
            $t->string('actor_platform_user_uuid');
            $t->string('actor_staff_key')->nullable();
            $t->string('action');
            $t->string('target_type');
            $t->string('target_key');
            $t->text('metadata_json');
            $t->string('ip_address')->nullable();
            $t->timestamp('occurred_at');
        });
        Schema::create('gestion_sensitive_access_events', function (Blueprint $t): void {
            $t->string('sensitive_access_event_key');
            $t->string('actor_platform_user_uuid');
            $t->string('staff_key')->nullable();
            $t->string('resource_type');
            $t->string('resource_key');
            $t->string('action');
            $t->string('reason');
            $t->string('ip_address')->nullable();
            $t->timestamp('occurred_at');
        });
        Schema::create('gestion_enrollments', function (Blueprint $t): void {
            $t->string('enrollment_key');
            $t->string('student_key');
            $t->string('academic_year_key');
            $t->string('status');
        });
        $year = (string) Str::ulid();
        $course = (string) Str::ulid();
        DB::table('gestion_installations')->insert(['installation_id' => 1]);
        DB::table('gestion_academic_years')->insert(['academic_year_key' => $year, 'year_number' => 2027, 'status' => 'preparation']);
        DB::table('gestion_courses')->insert(['course_key' => $course, 'academic_year_key' => $year, 'status' => 'active']);
        $this->cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        config(['enrollment-health.key_version' => 'health-v1', 'enrollment-health.keys' => ['health-v1' => base64_encode(random_bytes(32))]]);
        $this->importer = new PreEnrollmentImport($this->cipher, 'v1');
        $this->payload = ['academic_year_key' => $year, 'source_system' => 'legacy', 'source_course_label' => '2 Básico 2026', 'rows' => [['source_id' => '1', 'given_names' => 'Nombre sintético', 'document_type' => 'passport', 'document_number' => 'TEST-123', 'course_key' => $course, 'source_status' => 'active']]];
    }

    public function test_family_access_requires_active_link_and_closes_after_confirmation(): void
    {
        $db = DB::connection();
        $this->payload['rows'][0]['given_names'] = 'Nombre Segundo';
        $this->payload['rows'][0]['paternal_surname'] = 'Ejemplo';
        $this->payload['rows'][0]['maternal_surname'] = 'Prueba';
        $this->payload['rows'][0]['birth_date'] = '2015-01-01';
        $this->payload['rows'][0]['address_line'] = 'Domicilio';
        $this->payload['rows'][0]['region_code'] = '08';
        $this->payload['rows'][0]['commune_code'] = '08101';
        $this->payload['rows'][0]['profile'] = ['declared_nationality' => 'Chilena', 'lives_with' => 'Madre', 'previous_school' => 'Colegio', 'sibling_count' => 2, 'siblings_courses' => "2 Básico\n3 Básico"];
        $db->table('gestion_courses')->where('course_key', $this->payload['rows'][0]['course_key'])->update(['name' => '2 Básico']);
        $secondCourse = (string) Str::ulid();
        $db->table('gestion_courses')->insert(['course_key' => $secondCourse, 'academic_year_key' => $this->payload['academic_year_key'], 'status' => 'active', 'name' => '3 Básico']);
        $guardianProfile = ['declared_nationality' => 'Chilena', 'address_line' => 'Domicilio', 'education_level' => 'Media Completa', 'occupation' => 'Oficio', 'work_schedule' => 'Diurna'];
        $this->payload['rows'][0]['profile']['declared_sex'] = 'F';
        $this->payload['rows'][0]['profile']['is_new_student'] = true;
        $this->payload['rows'][0]['enrolled_on'] = '2025-03-03';
        $this->payload['rows'][0]['guardians'] = [['given_names' => 'Persona Ejemplo', 'document_number' => '11111111-1', 'relationship_label' => 'Madre', 'phone' => '555111', 'profile' => $guardianProfile, 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false]];
        $this->importer->import($db, $this->payload, 'school-a', 'admin', null);
        $key = $db->table('gestion_pre_enrollments')->value('pre_enrollment_key');
        $year = $this->payload['academic_year_key'];
        $db->table('gestion_people')->insert(['person_key' => 'person1', 'given_names' => 'Persona Ejemplo', 'document_type' => 'rut', 'document_number' => '11.111.111-1']);
        $db->table('gestion_guardians')->insert(['guardian_key' => 'guardian1', 'person_key' => 'person1']);
        $db->table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account1', 'guardian_key' => 'guardian1', 'platform_user_uuid' => 'guardian-user', 'status' => 'active']);
        (new PreEnrollmentGuardianLinks($this->cipher))->link($db, 'school-a', $year, $key, 1, 'guardian-user', 'admin', null);
        $family = new FamilyPreEnrollment($this->cipher, 'v1');
        self::assertSame([], $family->pending($db, 'school-a', 'guardian-user'));
        $family->setOpen($db, $year, true, 'admin', null);
        self::assertCount(1, $family->pending($db, 'school-a', 'guardian-user'));
        $db->table('gestion_courses')->where('course_key', $this->payload['rows'][0]['course_key'])->update(['education_level_code' => 'parvularia']);
        self::assertSame('parvularia', $family->pending($db, 'school-a', 'guardian-user')[0]['course_level']);
        self::assertSame('Nombre', $family->pending($db, 'school-a', 'guardian-user')[0]['first_name']);
        self::assertSame('Ejemplo', $family->pending($db, 'school-a', 'guardian-user')[0]['paternal_surname']);
        self::assertSame('F', $family->pending($db, 'school-a', 'guardian-user')[0]['declared_sex']);
        self::assertSame([], $family->pending($db, 'school-a', 'another-user'));
        try {
            $family->read($db, 'school-a', 'another-user', $key);
            self::fail('Una cuenta sin vínculo no debe ver la ficha.');
        } catch (HttpException $expected) {
            self::assertSame(404, $expected->getStatusCode());
        }
        try {
            $family->confirm($db, 'school-a', 'guardian-user', $key, 99, [], null);
            self::fail('Una revisión antigua no debe confirmarse.');
        } catch (ValidationException $expected) {
            self::assertStringContainsString('ficha cambió', $expected->getMessage());
        }
        self::assertSame(1, $family->read($db, 'school-a', 'guardian-user', $key)['revision_number']);
        self::assertFalse($family->read($db, 'school-a', 'guardian-user', $key)['record']['profile']['is_new_student']);
        self::assertSame(['2 Básico', '3 Básico'], array_column($family->read($db, 'school-a', 'guardian-user', $key)['courses'], 'name'));
        $allCourses = [$this->payload['rows'][0]['course_key'], $secondCourse];
        for ($i = 0; $i < 3; $i++) {
            $extra = (string) Str::ulid();
            $allCourses[] = $extra;
            $db->table('gestion_courses')->insert(['course_key' => $extra, 'academic_year_key' => $year, 'status' => 'active', 'name' => 'Curso '.$i.' '.str_repeat('largo', 16)]);
        }
        self::assertSame('2025-03-03', $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->value('source_enrolled_on'));
        self::assertSame(2, $family->saveDraft($db, 'school-a', 'guardian-user', $key, 1, [
            'email' => 'ejemplo@example.test',
            'profile' => ['is_new_student' => true, 'sibling_count' => 5, 'siblings_courses' => null, 'siblings_course_keys' => $allCourses],
            'guardian_contact' => ['phone' => '+56912345678'],
            'other_contacts' => [['given_names' => 'Contacto de prueba', 'document_number' => '12345678-5', 'relationship_label' => 'Padre', 'phone' => '555222', 'profile' => $guardianProfile, 'is_alternate_contact' => true, 'is_emergency_contact' => false]],
        ], null));
        self::assertCount(1, $family->pending($db, 'school-a', 'guardian-user'));
        self::assertSame('ejemplo@example.test', $family->read($db, 'school-a', 'guardian-user', $key)['record']['email']);
        self::assertFalse($family->read($db, 'school-a', 'guardian-user', $key)['record']['profile']['is_new_student']);
        self::assertSame('+56912345678', $family->read($db, 'school-a', 'guardian-user', $key)['record']['phone']);
        self::assertSame('+56912345678', $family->read($db, 'school-a', 'guardian-user', $key)['record']['guardian_contact']['phone']);
        self::assertSame('Contacto de prueba', $family->read($db, 'school-a', 'guardian-user', $key)['record']['other_contacts'][0]['given_names']);
        self::assertSame(3, $family->saveSensitive($db, 'school-a', 'guardian-user', $key, 2, 'health', ['allergies' => 'Dato sintético privado', 'allergies_status' => 'yes', 'treatments_status' => 'no', 'medications_status' => 'no', 'physical_activity_status' => 'yes', 'health_insurance' => 'Seguro Escolar', 'insurer' => 'FONASA'], null));
        self::assertSame('Dato sintético privado', $family->readSensitive($db, 'school-a', 'guardian-user', $key, 'health', null)['data']['allergies']);
        self::assertSame(4, $family->saveSensitive($db, 'school-a', 'guardian-user', $key, 3, 'declarations', ['image_permission' => 'no', 'support_network_data_permission' => 'yes', 'documentation_acknowledged' => 'yes', 'religion_option' => 'classes', 'judicial_restrictions_status' => 'yes', 'judicial_restrictions' => 'Medida sintética', 'pei_acknowledged' => 'yes', 'rules_acknowledged' => 'yes'], null));
        self::assertSame('no', $family->readSensitive($db, 'school-a', 'guardian-user', $key, 'declarations', null)['data']['image_permission']);
        self::assertArrayNotHasKey('_sensitive_health', $family->read($db, 'school-a', 'guardian-user', $key)['record']);
        $sensitiveRevision = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $key)->where('revision_number', 4)->first();
        $outer = $this->cipher->decrypt($sensitiveRevision->payload_ciphertext, $sensitiveRevision->payload_sha256, 'school-a', $key, 4, 'v1');
        self::assertStringNotContainsString('Dato sintético privado', json_encode($outer, JSON_THROW_ON_ERROR));
        try {
            $family->readSensitive($db, 'school-a', 'another-user', $key, 'health', null);
            self::fail('Otra cuenta no debe acceder a datos sensibles.');
        } catch (HttpException $expected) {
            self::assertSame(404, $expected->getStatusCode());
        }
        Carbon::setTestNow('2026-12-09 02:30:00 UTC');
        $family->confirm($db, 'school-a', 'guardian-user', $key, 4, ['address_line' => 'Domicilio de prueba'], null);
        Carbon::setTestNow();
        self::assertSame([], $family->pending($db, 'school-a', 'guardian-user'));
        $confirmation = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $key)->first();
        self::assertSame(5, $confirmation->revision_number);
        $snapshot = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $key)->where('revision_number', 5)->first();
        self::assertSame('Domicilio de prueba', $this->cipher->decrypt($snapshot->payload_ciphertext, $snapshot->payload_sha256, 'school-a', $key, 5, 'v1')['address_line']);
        $confirmed = $this->cipher->decrypt($snapshot->payload_ciphertext, $snapshot->payload_sha256, 'school-a', $key, 5, 'v1');
        self::assertSame('2026-12-08', $confirmed['enrolled_on']);
        self::assertFalse($confirmed['profile']['is_new_student']);
        self::assertSame($allCourses, $confirmed['profile']['siblings_course_keys']);
        self::assertNull($confirmed['profile']['siblings_courses']);
        self::assertSame('2025-03-03', $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $key)->value('source_enrolled_on'));
        self::assertSame('Dato sintético privado', $family->readSensitive($db, 'school-a', 'admin', $key, 'health', null, $year)['data']['allergies']);
        self::assertSame(6, $db->table('gestion_sensitive_access_events')->count());
        try {
            $family->saveSensitive($db, 'school-a', 'guardian-user', $key, 5, 'health', ['allergies' => 'Cambio'], null);
            self::fail('No debe permitir cambiar salud después de confirmar.');
        } catch (HttpException $expected) {
            self::assertSame(404, $expected->getStatusCode());
        }
        try {
            $family->confirm($db, 'school-a', 'guardian-user', $key, 5, [], null);
            self::fail('No debe permitir confirmar dos veces.');
        } catch (ValidationException $expected) {
            self::assertStringContainsString('ya fue confirmada', $expected->getMessage());
        }
        try {
            $family->saveDraft($db, 'school-a', 'guardian-user', $key, 5, [], null);
            self::fail('No debe permitir editar una ficha confirmada.');
        } catch (ValidationException $expected) {
            self::assertStringContainsString('ya fue confirmada', $expected->getMessage());
        }
        $family->setOpen($db, $year, false, 'admin', null);
        self::assertFalse($family->isOpen($db, $year));
    }

    public function test_pre_guardian_links_are_per_student_identity_checked_and_revocable(): void
    {
        $db = DB::connection();
        $guardian = ['given_names' => 'Persona Ejemplo', 'document_number' => '11111111-1', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false];
        $this->payload['rows'][0]['guardians'] = [$guardian];
        $second = $this->payload['rows'][0];
        $second['source_id'] = '2';
        $second['document_number'] = 'TEST-456';
        $this->payload['rows'][] = $second;
        $this->importer->import($db, $this->payload, 'school-a', 'actor', null);
        $db->table('gestion_people')->insert(['person_key' => 'person1', 'given_names' => 'Persona Ejemplo', 'document_type' => 'rut', 'document_number' => '11.111.111-1']);
        $db->table('gestion_guardians')->insert(['guardian_key' => 'guardian1', 'person_key' => 'person1']);
        $db->table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account1', 'guardian_key' => 'guardian1', 'platform_user_uuid' => 'user1', 'status' => 'active']);
        $keys = $db->table('gestion_pre_enrollments')->orderBy('source_id')->pluck('pre_enrollment_key')->all();
        $links = new PreEnrollmentGuardianLinks($this->cipher);
        $year = $this->payload['academic_year_key'];
        $db->table('gestion_guardian_account_links')->where('guardian_account_link_key', 'account1')->update(['status' => 'revoked', 'revoked_at' => now()]);
        self::assertNull($links->verifiedAccount($db, 'school-a', $year, $keys[0], 1, true));
        $db->table('gestion_guardian_account_links')->where('guardian_account_link_key', 'account1')->update(['status' => 'active', 'revoked_at' => null]);
        self::assertSame('user1', $links->verifiedAccount($db, 'school-a', $year, $keys[1], 1));
        $db->table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account2', 'guardian_key' => 'guardian1', 'platform_user_uuid' => 'user2', 'status' => 'active']);
        try {
            $links->verifiedAccount($db, 'school-a', $year, $keys[1], 1);
            self::fail('No se debe elegir una cuenta si hay más de una verificada.');
        } catch (ValidationException) {
            self::assertSame(0, $db->table('gestion_pre_guardian_links')->count());
        }
        $db->table('gestion_guardian_account_links')->where('guardian_account_link_key', 'account2')->update(['status' => 'revoked', 'revoked_at' => now()]);
        try {
            $links->verifiedAccount($db, 'school-a', $year, $keys[1], 2);
            self::fail('No se puede resolver una revisión obsoleta.');
        } catch (ValidationException) {
            self::assertSame(0, $db->table('gestion_pre_guardian_links')->count());
        }
        $links->link($db, 'school-a', $year, $keys[0], 1, 'user1', 'actor', null);
        $links->link($db, 'school-a', $year, $keys[0], 1, 'user1', 'actor', null);
        $links->link($db, 'school-a', $year, $keys[1], 1, 'user1', 'actor', null);
        self::assertSame(2, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
        $firstLink = $db->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $keys[0])->value('pre_guardian_link_key');
        $reader = new PreEnrollmentGuardianCandidates($this->cipher);
        $result = $reader->read($db, 'school-a', $year);
        self::assertTrue($result['guardian_links_available']);
        $firstStudent = collect($result['candidates'][0]['students'])->firstWhere('pre_enrollment_key', $keys[0]);
        self::assertSame('linked', $firstStudent['guardian_link_status']);
        self::assertSame('user1', $firstStudent['guardian_account_uuid']);
        self::assertSame($firstLink, $firstStudent['guardian_link_key']);
        $db->table('gestion_pre_guardian_links')->where('pre_guardian_link_key', $firstLink)->update(['revision_number' => 2]);
        $result = $reader->read($db, 'school-a', $year);
        self::assertSame('outdated', collect($result['candidates'][0]['students'])->firstWhere('pre_enrollment_key', $keys[0])['guardian_link_status']);
        $db->table('gestion_pre_guardian_links')->where('pre_guardian_link_key', $firstLink)->update(['revision_number' => 1]);
        try {
            $links->unlink($db, (string) Str::ulid(), $keys[0], $firstLink, 'actor', null);
            self::fail('No se puede desvincular usando otro año.');
        } catch (ValidationException) {
            self::assertSame(2, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
        }
        try {
            $links->unlink($db, $year, $keys[1], $firstLink, 'actor', null);
            self::fail('No se puede desvincular usando otra ficha.');
        } catch (ValidationException) {
            self::assertSame(2, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
        }
        $links->unlink($db, $year, $keys[0], $firstLink, 'actor', null);
        $result = $reader->read($db, 'school-a', $year);
        self::assertSame('unlinked', collect($result['candidates'][0]['students'])->firstWhere('pre_enrollment_key', $keys[0])['guardian_link_status']);
        self::assertNull(collect($result['candidates'][0]['students'])->firstWhere('pre_enrollment_key', $keys[0])['guardian_account_uuid']);
        self::assertSame('linked', collect($result['candidates'][0]['students'])->firstWhere('pre_enrollment_key', $keys[1])['guardian_link_status']);
        self::assertSame(1, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
        self::assertSame('revoked', $db->table('gestion_pre_guardian_links')->where('pre_guardian_link_key', $firstLink)->value('status'));
        self::assertSame(3, $db->table('gestion_audit_events')->whereIn('action', ['pre_enrollment.guardian_linked', 'pre_enrollment.guardian_unlinked'])->count());
        try {
            $links->link($db, 'school-a', $year, $keys[0], 2, 'user1', 'actor', null);
            self::fail('No se puede vincular una versión inexistente.');
        } catch (ValidationException) {
            self::assertSame(1, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
        }
        $this->expectException(ValidationException::class);
        $links->link($db, 'school-a', $year, $keys[0], 1, 'different-user', 'actor', null);
    }

    public function test_guardian_candidates_group_siblings_and_preserve_incomplete_records_for_review(): void
    {
        $db = DB::connection();
        $year = $this->payload['academic_year_key'];
        $otherCourse = (string) Str::ulid();
        $db->table('gestion_courses')->insert(['course_key' => $otherCourse, 'academic_year_key' => $year, 'status' => 'active', 'name' => 'Otro curso']);
        $guardian = ['given_names' => 'Persona Ejemplo', 'document_number' => '11.111.111-1', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false];
        $this->payload['rows'][0]['guardians'] = [$guardian];
        $this->payload['rows'][0]['profile'] = ['declared_sex' => 'F'];
        $second = $this->payload['rows'][0];
        $second['source_id'] = '2';
        $second['given_names'] = 'Otro estudiante';
        $second['paternal_surname'] = 'Álvarez';
        $second['maternal_surname'] = 'Muñoz';
        $second['document_number'] = 'TEST-456';
        $second['course_key'] = $otherCourse;
        $second['guardians'][0]['document_number'] = '11111111-1';
        $third = $second;
        $third['source_id'] = '3';
        $third['document_number'] = 'TEST-789';
        $third['guardians'][0]['document_number'] = '';
        $this->payload['rows'][] = $second;
        $this->payload['rows'][] = $third;
        $this->importer->import($db, $this->payload, 'school-a', 'actor', null);
        $reader = new PreEnrollmentGuardianCandidates($this->cipher);
        $result = $reader->read($db, 'school-a', $year);
        self::assertCount(1, $result['candidates']);
        self::assertCount(2, $result['candidates'][0]['students']);
        self::assertSame('Álvarez', collect($result['candidates'][0]['students'])->firstWhere('document_number', 'TEST-456')['paternal_surname']);
        self::assertSame('TEST-123', collect($result['candidates'][0]['students'])->firstWhere('name', 'Nombre sintético')['document_number']);
        self::assertSame('F', collect($result['candidates'][0]['students'])->firstWhere('name', 'Nombre sintético')['declared_sex']);
        self::assertSame('unlinked', $result['candidates'][0]['students'][0]['guardian_link_status']);
        self::assertCount(1, $result['incomplete']);
        self::assertSame('Muñoz', $result['incomplete'][0]['student']['maternal_surname']);
        self::assertFalse($result['candidates'][0]['requires_review']);
        Schema::drop('gestion_pre_guardian_links');
        $withoutLinks = $reader->read($db, 'school-a', $year);
        self::assertFalse($withoutLinks['guardian_links_available']);
        self::assertSame('unavailable', $withoutLinks['candidates'][0]['students'][0]['guardian_link_status']);
        self::assertSame(0, $db->table('gestion_students')->count());
        $firstKey = $db->table('gestion_pre_enrollments')->where('source_id', '1')->value('pre_enrollment_key');
        try {
            $reader->review($db, 'school-a', $year, $firstKey, 1, '12345678-5', 'actor', null);
            self::fail('No debe confirmar un RUN diferente.');
        } catch (ValidationException) {
            self::assertSame(0, $db->table('gestion_pre_guardian_reviews')->count());
        }
        try {
            $reader->review($db, 'school-a', (string) Str::ulid(), $firstKey, 1, '11111111-1', 'actor', null);
            self::fail('No debe confirmar una prematrícula de otro año.');
        } catch (ValidationException) {
            self::assertSame(0, $db->table('gestion_pre_guardian_reviews')->count());
        }
        $reader->review($db, 'school-a', $year, $firstKey, 1, '11111111-1', 'actor', null);
        $reader->review($db, 'school-a', $year, $firstKey, 1, '11111111-1', 'actor', null);
        self::assertSame(1, $db->table('gestion_pre_guardian_reviews')->count());
        self::assertSame(1, $db->table('gestion_audit_events')->where('action', 'pre_enrollment.guardian_reviewed')->count());
        self::assertTrue(collect($reader->read($db, 'school-a', $year)['candidates'][0]['students'])->firstWhere('pre_enrollment_key', $firstKey)['reviewed']);
        $secondKey = $db->table('gestion_pre_enrollments')->where('source_id', '2')->value('pre_enrollment_key');
        $second['guardians'][0]['given_names'] = 'Otro nombre';
        $encrypted = $this->cipher->encrypt($second, 'school-a', $secondKey, 2, 'v1');
        $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $secondKey, 'revision_number' => 2, 'payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256'], 'encryption_key_version' => 'v1', 'recorded_by_platform_user_uuid' => 'actor', 'recorded_at' => now()]);
        self::assertTrue($reader->read($db, 'school-a', $year)['candidates'][0]['requires_review']);
        try {
            $reader->review($db, 'school-a', $year, $secondKey, 1, '11111111-1', 'actor', null);
            self::fail('No debe confirmar una revisión anterior.');
        } catch (ValidationException) {
            self::assertSame(1, $db->table('gestion_pre_guardian_reviews')->count());
        }
        $this->expectException(RuntimeException::class);
        $reader->read($db, 'school-b', $year);
    }

    public function test_course_roster_limits_data_to_course_and_confirms_only_current_revision(): void
    {
        $db = DB::connection();
        $this->payload['rows'][0]['profile'] = ['declared_sex' => 'F', 'declared_nationality' => 'Prueba'];
        $this->importer->import($db, $this->payload, 'school-a', 'actor', null);
        $year = $this->payload['academic_year_key'];
        $course = $this->payload['rows'][0]['course_key'];
        $key = $db->table('gestion_pre_enrollments')->value('pre_enrollment_key');
        $roster = new PreEnrollmentCourseRoster($this->cipher);
        $result = $roster->read($db, 'school-a', $year, $course, 1);
        self::assertSame('Nombre sintético', $result['records'][0]['given_names']);
        self::assertSame('F', $result['records'][0]['declared_sex']);
        self::assertArrayNotHasKey('profile', $result['records'][0]);
        self::assertFalse($result['records'][0]['confirmed']);
        self::assertFalse($result['records'][0]['formalized']);
        self::assertArrayNotHasKey('guardians', $result['records'][0]);
        try {
            $roster->read($db, 'school-b', $year, $course, 1);
            self::fail('La ficha cifrada no debe abrirse con la identidad de otro colegio.');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
        $db->table('gestion_pre_enrollment_confirmations')->insert(['pre_enrollment_key' => $key, 'revision_number' => 1]);
        self::assertTrue($roster->read($db, 'school-a', $year, $course, 1)['records'][0]['confirmed']);
        $newRow = $this->payload['rows'][0];
        $newRow['profile']['declared_sex'] = 'M';
        $encrypted = $this->cipher->encrypt($newRow, 'school-a', $key, 2, 'v1');
        $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $key, 'revision_number' => 2, 'payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256'], 'encryption_key_version' => 'v1', 'recorded_by_platform_user_uuid' => 'actor', 'recorded_at' => now()]);
        self::assertFalse($roster->read($db, 'school-a', $year, $course, 1)['records'][0]['confirmed']);
        self::assertSame('M', $roster->read($db, 'school-a', $year, $course, 1)['records'][0]['declared_sex']);
        $newRow['profile']['declared_sex'] = 'valor no reconocido';
        $encrypted = $this->cipher->encrypt($newRow, 'school-a', $key, 3, 'v1');
        $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $key, 'revision_number' => 3, 'payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256'], 'encryption_key_version' => 'v1', 'recorded_by_platform_user_uuid' => 'actor', 'recorded_at' => now()]);
        self::assertSame('', $roster->read($db, 'school-a', $year, $course, 1)['records'][0]['declared_sex']);
        $this->expectException(ValidationException::class);
        $roster->read($db, 'school-a', $year, (string) Str::ulid(), 1);
    }

    public function test_preview_and_import_are_separate_and_retry_detects_duplicates(): void
    {
        $db = DB::connection();
        self::assertSame(0, $this->importer->assess($db, $this->payload, 'school-a')['requires_review']);
        self::assertSame(0, $db->table('gestion_pre_enrollments')->count());
        self::assertSame(1, $this->importer->import($db, $this->payload, 'school-a', 'actor', null)['imported']);
        self::assertSame(0, $db->table('gestion_enrollments')->count());
        self::assertStringNotContainsString('Nombre sintético', $db->table('gestion_pre_enrollment_revisions')->value('payload_ciphertext'));
        self::assertSame(1, $db->table('gestion_pre_enrollment_events')->count());
        self::assertSame(1, $this->importer->assess($db, $this->payload, 'school-a')['requires_review']);
        try {
            $this->importer->import($db, $this->payload, 'school-a', 'actor', null);
            self::fail('No debe repetir el lote.');
        } catch (ValidationException) {
            self::assertSame(1, $db->table('gestion_pre_enrollments')->count());
        }
        $this->expectException(RuntimeException::class);
        $this->importer->assess($db, $this->payload, 'school-b');
    }

    public function test_prekinder_cannot_be_a_pre_enrollment_destination(): void
    {
        $db = DB::connection();
        $course = $this->payload['rows'][0]['course_key'];
        $db->table('gestion_courses')->where('course_key', $course)->update(['grade_code' => 'nt1', 'name' => 'Prekínder']);
        self::assertSame(1, $this->importer->assess($db, $this->payload, 'school-a')['requires_review']);
        try {
            $this->importer->import($db, $this->payload, 'school-a', 'actor', null);
            self::fail('No debe importar prematrículas a Prekínder.');
        } catch (ValidationException) {
            self::assertSame(0, $db->table('gestion_pre_enrollments')->count());
        }
        $db->table('gestion_courses')->where('course_key', $course)->update(['grade_code' => null, 'name' => 'Pre-Kinder A']);
        self::assertSame(1, $this->importer->assess($db, $this->payload, 'school-a')['requires_review']);
    }

    public function test_incomplete_and_repeated_contacts_are_preserved_without_creating_people(): void
    {
        $db = DB::connection();
        $this->payload['rows'][0]['guardians'] = [
            ['given_names' => 'Contacto sintético', 'document_number' => '12.345.678-5', 'phone' => '111', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false],
            ['given_names' => 'Otro dato declarado', 'document_number' => '12.345.678-5', 'phone' => '222', 'is_primary_contact' => false, 'is_alternate_contact' => true, 'is_emergency_contact' => false],
            ['given_names' => '', 'document_number' => '', 'relationship_label' => 'Madre', 'profile' => ['declared_nationality' => 'Chilena'], 'is_primary_contact' => false, 'is_alternate_contact' => false, 'is_emergency_contact' => true],
        ];
        $preview = $this->importer->assess($db, $this->payload, 'school-a');
        self::assertSame(0, $preview['requires_review']);
        self::assertCount(2, $preview['rows'][0]['warnings']);
        $this->importer->import($db, $this->payload, 'school-a', 'actor', null);
        $revision = $db->table('gestion_pre_enrollment_revisions')->first();
        $snapshot = $this->cipher->decrypt($revision->payload_ciphertext, $revision->payload_sha256, 'school-a', $revision->pre_enrollment_key, 1, 'v1');
        self::assertSame($this->payload['rows'][0]['guardians'], $snapshot['guardians']);
        self::assertSame(0, $db->table('gestion_people')->count());
        self::assertSame(0, $db->table('gestion_enrollments')->count());
    }

    public function test_incomplete_or_invalid_contact_cannot_claim_a_confirmed_person(): void
    {
        $this->payload['rows'][0]['guardians'] = [[
            'given_names' => '', 'document_number' => 'incorrecto', 'existing_person_key' => (string) Str::ulid(),
            'existing_person_review' => str_repeat('a', 64), 'is_primary_contact' => true,
            'is_alternate_contact' => false, 'is_emergency_contact' => false,
        ]];
        $preview = $this->importer->assess(DB::connection(), $this->payload, 'school-a');
        self::assertSame(1, $preview['requires_review']);
        self::assertNotEmpty($preview['rows'][0]['warnings']);
        self::assertSame([], $preview['rows'][0]['matches']);
    }

    public function test_invalid_course_withdrawal_and_duplicate_document_require_review(): void
    {
        $row = $this->payload['rows'][0];
        $this->payload['rows'] = [$row, [...$row, 'source_id' => '2', 'course_key' => (string) Str::ulid(), 'source_status' => 'withdrawn']];
        $result = $this->importer->assess(DB::connection(), $this->payload, 'school-a');
        self::assertSame(1, $result['requires_review']);
        self::assertCount(3, $result['rows'][1]['issues']);
    }

    public function test_failed_audit_rolls_back_the_whole_import(): void
    {
        DB::statement("CREATE TRIGGER reject_pre_audit BEFORE INSERT ON gestion_audit_events BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");

        try {
            $this->importer->import(DB::connection(), $this->payload, 'school-a', 'actor', null);
            self::fail('El fallo de auditoría debe revertir el lote.');
        } catch (QueryException) {
            self::assertSame(0, DB::table('gestion_pre_enrollments')->count());
            self::assertSame(0, DB::table('gestion_pre_enrollment_revisions')->count());
            self::assertSame(0, DB::table('gestion_pre_enrollment_events')->count());
        }
    }

    public function test_existing_student_and_guardian_require_explicit_confirmation_without_overwriting(): void
    {
        $person = (string) Str::ulid();
        $student = (string) Str::ulid();
        $guardian = (string) Str::ulid();
        DB::table('gestion_people')->insert([
            ['person_key' => $person, 'given_names' => 'Nombre anterior', 'document_type' => 'passport', 'document_number' => 'TEST-123', 'phone' => null],
            ['person_key' => $guardian, 'given_names' => 'Apoderado anterior', 'document_type' => 'rut', 'document_number' => '12345678-5', 'phone' => '111'],
        ]);
        DB::table('gestion_students')->insert(['student_key' => $student, 'person_key' => $person, 'status' => 'active']);
        $this->payload['rows'][0]['guardians'] = [['given_names' => 'Apoderado nuevo', 'document_number' => '12.345.678-5', 'phone' => '222', 'is_primary_contact' => false, 'is_alternate_contact' => true, 'is_emergency_contact' => false]];
        $preview = $this->importer->assess(DB::connection(), $this->payload, 'school-a');
        self::assertSame(1, $preview['requires_review']);
        self::assertCount(1, $preview['rows'][0]['matches']);
        $this->payload['rows'][0]['existing_student_key'] = $student;
        $this->payload['rows'][0]['existing_student_review'] = $preview['rows'][0]['matches'][0]['review_token'];
        $this->payload['rows'][0]['guardians'][0]['existing_person_key'] = $guardian;
        $preview = $this->importer->assess(DB::connection(), $this->payload, 'school-a');
        $this->payload['rows'][0]['guardians'][0]['existing_person_review'] = $preview['rows'][0]['matches'][1]['review_token'];
        self::assertSame(0, $this->importer->assess(DB::connection(), $this->payload, 'school-a')['requires_review']);
        DB::table('gestion_people')->where('person_key', $guardian)->update(['phone' => '333']);
        self::assertSame(1, $this->importer->assess(DB::connection(), $this->payload, 'school-a')['requires_review']);
        DB::table('gestion_people')->where('person_key', $guardian)->update(['phone' => '111']);
        $this->importer->import(DB::connection(), $this->payload, 'school-a', 'actor', null);
        self::assertSame($student, DB::table('gestion_pre_enrollments')->value('student_key'));
        self::assertSame('Apoderado anterior', DB::table('gestion_people')->where('person_key', $guardian)->value('given_names'));
        self::assertSame('111', DB::table('gestion_people')->where('person_key', $guardian)->value('phone'));
    }

    public function test_existing_alternate_and_emergency_contacts_do_not_block_import_or_gain_access(): void
    {
        $db = DB::connection();
        $guardian = (string) Str::ulid();
        $db->table('gestion_people')->insert(['person_key' => $guardian, 'given_names' => 'Contacto registrado', 'document_type' => 'rut', 'document_number' => '12345678-5', 'phone' => '111']);
        $this->payload['rows'][0]['guardians'] = [
            ['given_names' => 'Contacto alternativo', 'document_number' => '12345678-5', 'phone' => '222', 'is_primary_contact' => false, 'is_alternate_contact' => true, 'is_emergency_contact' => false],
            ['given_names' => 'Contacto emergencia', 'document_number' => '12.345.678-5', 'is_primary_contact' => false, 'is_alternate_contact' => false, 'is_emergency_contact' => true],
        ];
        $preview = $this->importer->assess($db, $this->payload, 'school-a');
        self::assertSame(0, $preview['requires_review']);
        self::assertSame([], $preview['rows'][0]['issues']);
        self::assertSame([], $preview['rows'][0]['matches']);
        self::assertSame(1, $this->importer->import($db, $this->payload, 'school-a', 'actor', null)['imported']);
        self::assertSame(0, $db->table('gestion_pre_guardian_links')->count());
        self::assertSame('111', $db->table('gestion_people')->where('person_key', $guardian)->value('phone'));
    }

    public function test_primary_guardian_can_be_declared_for_students_in_different_courses_without_automatic_linking(): void
    {
        $db = DB::connection();
        $guardian = (string) Str::ulid();
        $db->table('gestion_people')->insert(['person_key' => $guardian, 'given_names' => 'Apoderado registrado', 'document_type' => 'rut', 'document_number' => '12345678-5', 'phone' => '111']);
        $this->payload['rows'][0]['guardians'] = [['given_names' => 'Apoderado declarado', 'document_number' => '12.345.678-5', 'phone' => '222', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false]];
        $this->importer->import($db, $this->payload, 'school-a', 'actor', null);

        $otherCourse = (string) Str::ulid();
        $db->table('gestion_courses')->insert(['course_key' => $otherCourse, 'academic_year_key' => $this->payload['academic_year_key'], 'status' => 'active']);
        $this->payload['rows'][0]['course_key'] = $otherCourse;
        $this->payload['rows'][0]['source_id'] = '2';
        $this->payload['rows'][0]['document_number'] = 'TEST-456';
        $preview = $this->importer->assess($db, $this->payload, 'school-a');
        self::assertSame(0, $preview['requires_review']);
        self::assertSame([], $preview['rows'][0]['issues']);
        self::assertSame([], $preview['rows'][0]['matches']);
        self::assertSame(1, $this->importer->import($db, $this->payload, 'school-a', 'actor', null)['imported']);
        self::assertSame(2, $db->table('gestion_pre_enrollments')->count());
        self::assertSame(0, $db->table('gestion_pre_guardian_links')->count());
        self::assertSame('111', $db->table('gestion_people')->where('person_key', $guardian)->value('phone'));
    }

    public function test_ambiguous_primary_guardian_does_not_block_import_or_allow_an_unverified_selection(): void
    {
        $db = DB::connection();
        foreach (['Uno', 'Dos'] as $name) {
            $db->table('gestion_people')->insert(['person_key' => (string) Str::ulid(), 'given_names' => $name, 'document_type' => 'rut', 'document_number' => '12345678-5']);
        }
        $this->payload['rows'][0]['guardians'] = [['given_names' => 'Contacto', 'document_number' => '12345678-5', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false]];
        $preview = $this->importer->assess($db, $this->payload, 'school-a');
        self::assertSame(0, $preview['requires_review']);
        self::assertNotEmpty($preview['rows'][0]['warnings']);
        $this->payload['rows'][0]['guardians'][0]['existing_person_key'] = (string) Str::ulid();
        $this->payload['rows'][0]['guardians'][0]['existing_person_review'] = str_repeat('a', 64);
        self::assertSame(1, $this->importer->assess($db, $this->payload, 'school-a')['requires_review']);
    }

    public function test_encryption_binds_revision_record_and_school(): void
    {
        $cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        $snapshot = $cipher->encrypt(['name' => 'Ejemplo'], 'school-a', 'record', 1, 'v1');
        self::assertSame(['name' => 'Ejemplo'], $cipher->decrypt($snapshot['ciphertext'], $snapshot['sha256'], 'school-a', 'record', 1, 'v1'));
        $this->expectException(RuntimeException::class);
        $cipher->decrypt($snapshot['ciphertext'], $snapshot['sha256'], 'school-a', 'record', 2, 'v1');
    }

    public function test_ambiguous_identity_and_existing_active_enrollment_are_not_imported(): void
    {
        $person = (string) Str::ulid();
        $student = (string) Str::ulid();
        DB::table('gestion_people')->insert(['person_key' => $person, 'given_names' => 'Persona', 'document_type' => 'passport', 'document_number' => 'TEST-123']);
        DB::table('gestion_students')->insert(['student_key' => $student, 'person_key' => $person, 'status' => 'active']);
        DB::table('gestion_enrollments')->insert(['enrollment_key' => (string) Str::ulid(), 'student_key' => $student, 'academic_year_key' => $this->payload['academic_year_key'], 'status' => 'active']);
        $preview = $this->importer->assess(DB::connection(), $this->payload, 'school-a');
        $this->payload['rows'][0]['existing_student_key'] = $student;
        $this->payload['rows'][0]['existing_student_review'] = $preview['rows'][0]['matches'][0]['review_token'];
        self::assertSame(1, $this->importer->assess(DB::connection(), $this->payload, 'school-a')['requires_review']);
        DB::table('gestion_people')->insert(['person_key' => (string) Str::ulid(), 'given_names' => 'Duplicada', 'document_type' => 'passport', 'document_number' => 'TEST-123']);
        $preview = $this->importer->assess(DB::connection(), $this->payload, 'school-a');
        self::assertSame(1, $preview['requires_review']);
        self::assertStringContainsString('varias personas', implode(' ', $preview['rows'][0]['issues']));
    }
}
