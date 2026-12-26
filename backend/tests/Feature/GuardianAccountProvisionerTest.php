<?php

namespace Tests\Feature;

use App\Enrollment\GuardianAccountEditor;
use App\Enrollment\GuardianAccountProvisioner;
use App\Enrollment\GuardianAccountUpdate;
use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentGuardianLinks;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\CatalogTestCase;

class GuardianAccountProvisionerTest extends CatalogTestCase
{
    private $schoolDb;

    private $school;

    private $actor;

    private $cipher;

    private $pre;

    private $year;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.guardian_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $this->schoolDb = DB::connection('guardian_test');
        $schema = $this->schoolDb->getSchemaBuilder();
        $schema->create('gestion_installations', function (Blueprint $t) {
            $t->integer('installation_id')->primary();
        });
        $schema->create('gestion_academic_years', function (Blueprint $t) {
            $t->string('academic_year_key')->primary();
        });
        $schema->create('gestion_pre_enrollments', function (Blueprint $t) {
            $t->string('pre_enrollment_key')->primary();
            $t->string('academic_year_key');
            $t->string('status');
            $t->string('student_key')->nullable();
        });
        $schema->create('gestion_pre_enrollment_revisions', function (Blueprint $t) {
            $t->string('pre_enrollment_key');
            $t->integer('revision_number');
            $t->binary('payload_ciphertext');
            $t->string('payload_sha256');
            $t->string('encryption_key_version');
        });
        $schema->create('gestion_people', function (Blueprint $t) {
            $t->string('person_key')->primary();
            $t->string('document_type')->nullable();
            $t->string('document_number')->nullable();
            $t->string('given_names');
            $t->timestamps();
        });
        $schema->create('gestion_guardians', function (Blueprint $t) {
            $t->string('guardian_key')->primary();
            $t->string('person_key')->unique();
            $t->timestamps();
        });
        $schema->create('gestion_student_guardians', function (Blueprint $t) {
            $t->string('student_guardian_key')->nullable();
            $t->string('student_key');
            $t->string('guardian_key');
            $t->boolean('is_primary_contact');
            $t->boolean('is_alternate_contact')->default(false);
            $t->boolean('is_emergency_contact')->default(false);
            $t->date('effective_from')->nullable();
            $t->date('effective_until')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('gestion_guardian_account_links', function (Blueprint $t) {
            $t->string('guardian_account_link_key')->primary();
            $t->string('guardian_key');
            $t->string('platform_user_uuid');
            $t->string('status');
            $t->string('verified_by_platform_user_uuid');
            $t->timestamp('verified_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
        $schema->create('gestion_pre_guardian_links', function (Blueprint $t) {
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
        $schema->create('gestion_audit_events', function (Blueprint $t) {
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
        $this->school = School::factory()->create(['status' => 'active']);
        $this->actor = User::factory()->create();
        $this->cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        $this->pre = (string) Str::ulid();
        $this->year = (string) Str::ulid();
        $encrypted = $this->cipher->encrypt(['guardians' => [['given_names' => 'Persona Ejemplo', 'document_number' => '11.111.111-1', 'is_primary_contact' => true]]], $this->school->uuid, $this->pre, 1, 'v1');
        $this->schoolDb->table('gestion_installations')->insert(['installation_id' => 1]);
        $this->schoolDb->table('gestion_academic_years')->insert(['academic_year_key' => $this->year]);
        $this->schoolDb->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $this->pre, 'academic_year_key' => $this->year, 'status' => 'pending']);
        $this->schoolDb->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $this->pre, 'revision_number' => 1, 'payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256'], 'encryption_key_version' => 'v1']);
    }

    private function create(): array
    {
        return (new GuardianAccountProvisioner($this->cipher))->create($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, 1, 'Nombre.Ejemplo', 'ExamplePassword14!', $this->actor->id, $this->actor->uuid, null);
    }

    public function test_formalized_student_reuses_primary_guardian_without_run(): void
    {
        $encrypted = $this->cipher->encrypt(['guardians' => [['given_names' => 'Persona Ejemplo', 'is_primary_contact' => true]]], $this->school->uuid, $this->pre, 1, 'v1');
        $this->schoolDb->table('gestion_pre_enrollment_revisions')->update(['payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256']]);
        $this->schoolDb->table('gestion_pre_enrollments')->where('pre_enrollment_key', $this->pre)->update(['status' => 'formalized', 'student_key' => 'student']);
        $this->schoolDb->table('gestion_people')->insert(['person_key' => 'person', 'given_names' => 'Persona Ejemplo']);
        $this->schoolDb->table('gestion_guardians')->insert(['guardian_key' => 'guardian', 'person_key' => 'person']);
        $this->schoolDb->table('gestion_student_guardians')->insert(['student_key' => 'student', 'guardian_key' => 'guardian', 'is_primary_contact' => true]);

        $this->create();

        $this->assertSame(1, $this->schoolDb->table('gestion_people')->count());
        $this->assertSame('guardian', $this->schoolDb->table('gestion_guardian_account_links')->value('guardian_key'));
    }

    public function test_formalized_student_without_primary_gets_explicitly_created_guardian(): void
    {
        $encrypted = $this->cipher->encrypt(['guardians' => []], $this->school->uuid, $this->pre, 1, 'v1');
        $this->schoolDb->table('gestion_pre_enrollment_revisions')->update(['payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256']]);
        $this->schoolDb->table('gestion_pre_enrollments')->where('pre_enrollment_key', $this->pre)->update(['status' => 'formalized', 'student_key' => 'student']);
        (new GuardianAccountProvisioner($this->cipher))->create($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, 1, 'Nombre.Ejemplo', 'ExamplePassword14!', $this->actor->id, $this->actor->uuid, null, 'Persona Ejemplo');
        $contact = $this->schoolDb->table('gestion_student_guardians')->first();
        $this->assertSame('student', $contact->student_key);
        $this->assertSame($contact->guardian_key, $this->schoolDb->table('gestion_guardian_account_links')->value('guardian_key'));
    }

    public function test_creates_account_and_links_student(): void
    {
        $result = $this->create();
        $user = DB::table('users')->where('uuid', $result['account_uuid'])->first();
        self::assertSame('active', $user->status);
        self::assertSame('nombre.ejemplo', $user->username);
        self::assertNull($user->email);
        self::assertSame('active', DB::table('school_memberships')->where('user_id', $user->id)->value('status'));
        self::assertSame(1, $this->schoolDb->table('gestion_pre_guardian_links')->count());
        self::assertSame(1, DB::table('audit_events')->where('action', 'guardian.account_provisioning_completed')->count());
        try {
            $this->create();
            self::fail('No debe duplicar una cuenta activa.');
        } catch (ValidationException) {
        }
        self::assertSame(1, $this->schoolDb->table('gestion_guardian_account_links')->count());
    }

    public function test_account_can_be_created_later_using_the_corrected_current_guardian_revision(): void
    {
        $payload = ['guardians' => [['given_names' => 'Nombre corregido', 'document_number' => '12.345.678-5', 'is_primary_contact' => true]]];
        $sealed = $this->cipher->encrypt($payload, $this->school->uuid, $this->pre, 2, 'v1');
        $this->schoolDb->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $this->pre, 'revision_number' => 2, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => 'v1']);
        self::assertSame(0, $this->schoolDb->table('gestion_pre_guardian_links')->count());
        $result = (new GuardianAccountProvisioner($this->cipher))->create($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, 2, 'usuario.corregido', 'ExamplePassword14!', $this->actor->id, $this->actor->uuid, null);
        self::assertSame('Nombre corregido', DB::table('users')->where('uuid', $result['account_uuid'])->value('name'));
        self::assertSame(2, $this->schoolDb->table('gestion_pre_guardian_links')->where('pre_enrollment_key', $this->pre)->value('revision_number'));
    }

    public function test_creates_account_for_incomplete_guardian_only_for_selected_student(): void
    {
        $payload = ['guardians' => [['given_names' => 'Persona Ejemplo', 'document_number' => '12345678-9', 'is_primary_contact' => true]]];
        $encrypted = $this->cipher->encrypt($payload, $this->school->uuid, $this->pre, 1, 'v1');
        $this->schoolDb->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $this->pre)->update(['payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256']]);
        $other = (string) Str::ulid();
        $otherPayload = $this->cipher->encrypt($payload, $this->school->uuid, $other, 1, 'v1');
        $this->schoolDb->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $other, 'academic_year_key' => $this->year, 'status' => 'pending']);
        $this->schoolDb->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $other, 'revision_number' => 1, 'payload_ciphertext' => $otherPayload['ciphertext'], 'payload_sha256' => $otherPayload['sha256'], 'encryption_key_version' => 'v1']);
        $result = $this->create();
        self::assertSame('active', DB::table('users')->where('uuid', $result['account_uuid'])->value('status'));
        self::assertNull($this->schoolDb->table('gestion_people')->value('document_number'));
        self::assertSame([$this->pre], $this->schoolDb->table('gestion_pre_guardian_links')->pluck('pre_enrollment_key')->all());
        self::assertSame($result['account_uuid'], (new PreEnrollmentGuardianLinks($this->cipher))->verifiedAccount($this->schoolDb, $this->school->uuid, $this->year, $this->pre, 1));
        self::assertTrue((bool) json_decode($this->schoolDb->table('gestion_audit_events')->where('action', 'pre_enrollment.guardian_account_created')->value('metadata_json'), true)['identity_incomplete']);
    }

    public function test_administrator_supplies_name_when_no_primary_contact_exists(): void
    {
        $encrypted = $this->cipher->encrypt(['guardians' => []], $this->school->uuid, $this->pre, 1, 'v1');
        $this->schoolDb->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $this->pre)->update(['payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256']]);
        $service = new GuardianAccountProvisioner($this->cipher);
        try {
            $service->create($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, 1, 'persona', 'ExamplePassword14!', $this->actor->id, $this->actor->uuid, null);
            self::fail('Debe solicitar el nombre que no está en la ficha.');
        } catch (ValidationException) {
            self::assertSame(0, $this->schoolDb->table('gestion_pre_guardian_links')->count());
        }
        $service->create($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, 1, 'persona', 'ExamplePassword14!', $this->actor->id, $this->actor->uuid, null, 'Persona Ejemplo');
        self::assertSame('Persona Ejemplo', $this->schoolDb->table('gestion_people')->value('given_names'));
    }

    public function test_creation_links_only_unambiguous_current_siblings_without_restoring_revoked_links(): void
    {
        $add = function (string $year, string $status, array $guardians): string {
            $key = (string) Str::ulid();
            $sealed = $this->cipher->encrypt(['guardians' => $guardians], $this->school->uuid, $key, 1, 'v1');
            $this->schoolDb->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $key, 'academic_year_key' => $year, 'status' => $status]);
            $this->schoolDb->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $key, 'revision_number' => 1, 'payload_ciphertext' => $sealed['ciphertext'], 'payload_sha256' => $sealed['sha256'], 'encryption_key_version' => 'v1']);

            return $key;
        };
        $guardian = ['given_names' => 'Persona Ejemplo', 'document_number' => '11111111-1', 'is_primary_contact' => true];
        $sibling = $add($this->year, 'pending', [$guardian]);
        $different = $add($this->year, 'pending', [['given_names' => 'Otro', 'document_number' => '12345678-5', 'is_primary_contact' => true]]);
        $ambiguous = $add($this->year, 'pending', [$guardian, $guardian]);
        $oldYear = $add((string) Str::ulid(), 'pending', [$guardian]);
        $withdrawn = $add($this->year, 'not_continuing', [$guardian]);
        $revoked = $add($this->year, 'pending', [$guardian]);
        $this->schoolDb->table('gestion_pre_guardian_links')->insert(['pre_guardian_link_key' => (string) Str::ulid(), 'pre_enrollment_key' => $revoked, 'revision_number' => 1, 'guardian_account_link_key' => 'previous', 'status' => 'revoked', 'linked_by_platform_user_uuid' => $this->actor->uuid, 'linked_at' => now()]);

        $this->create();
        $active = $this->schoolDb->table('gestion_pre_guardian_links')->where('status', 'active')->pluck('pre_enrollment_key')->all();
        self::assertEqualsCanonicalizing([$this->pre, $sibling], $active);
        foreach ([$different, $ambiguous, $oldYear, $withdrawn, $revoked] as $excluded) {
            self::assertNotContains($excluded, $active);
        }
        self::assertSame(1, $this->schoolDb->table('gestion_audit_events')->where('action', 'pre_enrollment.guardian_linked')->count());
    }

    public function test_generated_password_must_use_the_primary_guardian_run(): void
    {
        $service = new GuardianAccountProvisioner($this->cipher);
        try {
            $service->create($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, 1, 'nombre.ejemplo', '22222222-ABC234', $this->actor->id, $this->actor->uuid, null);
            self::fail('No debe aceptar otro RUN con la política generada.');
        } catch (ValidationException) {
            self::assertFalse(DB::table('users')->where('username', 'nombre.ejemplo')->exists());
        }
        $result = $service->create($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, 1, 'nombre.ejemplo', '11111111-ABC234', $this->actor->id, $this->actor->uuid, null);
        self::assertTrue(Hash::check('11111111-ABC234', DB::table('users')->where('uuid', $result['account_uuid'])->value('password')));
    }

    public function test_update_validates_generated_password_against_verified_guardian_and_current_revision(): void
    {
        config(['session.driver' => 'database', 'session.connection' => null]);
        DB::getSchemaBuilder()->create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
        });
        $account = $this->create();
        $userId = DB::table('users')->where('uuid', $account['account_uuid'])->value('id');
        DB::table('sessions')->insert(['id' => 'session-test', 'user_id' => $userId]);
        $update = new GuardianAccountUpdate(new PreEnrollmentGuardianLinks($this->cipher), app(GuardianAccountEditor::class));
        $apply = fn ($revision, $password) => $update->update($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, $revision, $this->actor->id, ['password' => $password], null);
        foreach ([[1, '22222222-ABC234'], [2, '11111111-ABC234']] as [$revision, $password]) {
            try {
                $apply($revision, $password);
                self::fail('No debe aceptar un RUN ajeno o una revisión antigua.');
            } catch (ValidationException) {
                self::assertTrue(Hash::check('ExamplePassword14!', DB::table('users')->where('uuid', $account['account_uuid'])->value('password')));
            }
        }
        $apply(1, '11111111-ABC234');
        self::assertTrue(Hash::check('11111111-ABC234', DB::table('users')->where('uuid', $account['account_uuid'])->value('password')));
        self::assertSame(0, DB::table('sessions')->where('user_id', $userId)->count());
        self::assertSame(1, DB::table('audit_events')->where('action', 'guardian.account_updated')->count());
    }

    public function test_failed_school_write_keeps_account_disabled_and_retry_completes(): void
    {
        $this->schoolDb->unprepared("CREATE TRIGGER fail_link BEFORE INSERT ON gestion_pre_guardian_links BEGIN SELECT RAISE(ABORT, 'simulated'); END");
        try {
            $this->create();
            self::fail('Debe fallar la escritura escolar.');
        } catch (QueryException) {
        }
        self::assertSame('disabled', DB::table('users')->where('username', 'nombre.ejemplo')->value('status'));
        self::assertSame(0, $this->schoolDb->table('gestion_people')->count());
        $this->schoolDb->unprepared('DROP TRIGGER fail_link');
        $result = $this->create();
        self::assertSame('active', DB::table('users')->where('uuid', $result['account_uuid'])->value('status'));
        self::assertSame(1, $this->schoolDb->table('gestion_pre_guardian_links')->count());
    }

    public function test_activation_failure_can_resume_without_duplicating_school_links(): void
    {
        DB::unprepared("CREATE TRIGGER fail_activation BEFORE UPDATE ON users WHEN NEW.status = 'active' AND OLD.status = 'disabled' BEGIN SELECT RAISE(ABORT, 'simulated'); END");
        try {
            $this->create();
            self::fail('Debe fallar la activación.');
        } catch (QueryException) {
        }
        self::assertSame('disabled', DB::table('users')->where('username', 'nombre.ejemplo')->value('status'));
        self::assertSame(1, $this->schoolDb->table('gestion_pre_guardian_links')->count());
        DB::unprepared('DROP TRIGGER fail_activation');
        $result = $this->create();
        self::assertSame('active', DB::table('users')->where('uuid', $result['account_uuid'])->value('status'));
        self::assertSame(1, $this->schoolDb->table('gestion_pre_guardian_links')->count());
        self::assertSame(1, $this->schoolDb->table('gestion_guardian_account_links')->count());
    }

    public function test_rejects_existing_username_and_stale_revision_without_creating_links(): void
    {
        User::factory()->create(['username' => 'nombre.ejemplo']);
        try {
            $this->create();
            self::fail('No debe apropiarse de una cuenta existente.');
        } catch (ValidationException) {
            self::assertSame(0, $this->schoolDb->table('gestion_guardian_account_links')->count());
        }
        try {
            (new GuardianAccountProvisioner($this->cipher))->create($this->schoolDb, $this->school->id, $this->school->uuid, $this->year, $this->pre, 2, 'otro.usuario', 'ExamplePassword14!', $this->actor->id, $this->actor->uuid, null);
            self::fail('No debe usar una ficha desactualizada.');
        } catch (ValidationException) {
            self::assertFalse(DB::table('users')->where('username', 'otro.usuario')->exists());
        }
    }
}
