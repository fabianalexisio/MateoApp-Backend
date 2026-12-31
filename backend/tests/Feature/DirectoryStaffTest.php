<?php

namespace Tests\Feature;

use App\CatalogAudit;
use App\ExternalIdentityLinkService;
use App\ExternalIdentityProviderService;
use App\Mail\SchoolInvitationMail;
use App\Mail\VerificationCodeMail;
use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use App\Models\User;
use App\Models\UserAuthIdentity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\CatalogTestCase;

class DirectoryStaffTest extends CatalogTestCase
{
    /** @var list<string> */
    private array $databaseFiles = [];

    public function test_xlsx_reading_is_authorized_and_does_not_import(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $admin);
        $path = tempnam(sys_get_temp_dir(), 'staff-xlsx-');
        copy(__DIR__.'/../Fixtures/staff-import.xlsx', $path);
        $zip = new \ZipArchive;
        self::assertTrue($zip->open($path) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('EJEMPLO_NO_IMPORTAR', 'id-ejemplo', $sheet));
        $zip->close();
        try {
            $upload = fn () => new UploadedFile($path, 'funcionarios.xlsx', null, null, true);
            $url = "/api/v1/catalog/schools/{$school->uuid}/directory/staff-import/xlsx";
            $this->actingAs(User::factory()->create()->refresh())->postJson($url, ['file' => $upload()])->assertForbidden();
            $this->actingAs($admin)->postJson($url, ['file' => $upload()])->assertOk()
                ->assertJsonPath('data.rows.0.source_id', 'id-ejemplo')
                ->assertJsonPath('data.rows.0.positions.0', 'Director')
                ->assertJsonPath('data.rows.0.roles.0', 'school_leadership');
            self::assertSame(0, DB::connection($db)->table('gestion_staff')->count());
            $zip = new \ZipArchive;
            self::assertTrue($zip->open($path) === true);
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<x:v>id-ejemplo</x:v>', '<x:f>1+1</x:f><x:v>2</x:v>', $sheet));
            $zip->close();
            $this->postJson($url, ['file' => $upload()])->assertUnprocessable();
        } finally {
            @unlink($path);
        }
    }

    public function test_staff_import_reviews_and_writes_pending_roles_without_creating_accounts(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $admin);
        $schema = Schema::connection($db);
        $schema->create('gestion_installations', fn (Blueprint $t) => [$t->integer('installation_id'), $t->uuid('school_uuid')]);
        DB::connection($db)->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid]);
        $schema->create('gestion_staff_import_items', function (Blueprint $t): void {
            $t->string('import_item_key')->primary();
            $t->string('batch_key');
            $t->string('source_system');
            $t->string('source_id');
            $t->string('staff_key');
            $t->string('imported_by_platform_user_uuid');
            $t->timestamp('imported_at');
            $t->unique(['source_system', 'source_id']);
        });
        $schema->create('gestion_staff_import_pending_roles', function (Blueprint $t): void {
            $t->string('import_item_key');
            $t->string('role_key');
            $t->primary(['import_item_key', 'role_key']);
        });
        $payload = ['source_system' => 'mateo_laravel', 'rows' => [[
            'source_id' => '101', 'given_names' => 'Ana', 'paternal_surname' => 'Ejemplo', 'maternal_surname' => '',
            'document_type' => 'rut', 'document_number' => '12.345.678-5', 'email' => 'ana@example.test',
            'birth_date' => '', 'phone' => '', 'positions' => ['Docente'], 'roles' => ['teacher'],
        ]]];
        $url = "/api/v1/catalog/schools/{$school->uuid}/directory/staff-import";
        $outsider = User::factory()->create()->refresh();
        $this->actingAs($outsider)->postJson("$url/preview", $payload)->assertForbidden();
        $this->actingAs($admin)->postJson("$url/preview", $payload)->assertOk()->assertJsonPath('data.blocking', 0);
        self::assertSame(0, DB::connection($db)->table('gestion_staff')->count());
        $duplicate = $payload;
        $duplicate['rows'][] = $payload['rows'][0];
        $this->postJson("$url/preview", $duplicate)->assertOk()->assertJsonPath('data.blocking', 1);
        $this->postJson($url, $duplicate)->assertUnprocessable();
        $invalid = $payload;
        $invalid['rows'][0]['roles'] = ['school_admin'];
        $this->postJson($url, $invalid)->assertUnprocessable();
        self::assertSame(0, DB::connection($db)->table('gestion_staff')->count());
        $schema->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson($url, $payload)->assertStatus(503);
        self::assertSame(0, DB::connection($db)->table('gestion_staff')->count());
        $schema->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.imported', 1);
        self::assertSame('teacher', DB::connection($db)->table('gestion_staff_import_pending_roles')->value('role_key'));
        $this->assertDatabaseMissing('users', ['email' => 'ana@example.test']);
        $this->postJson("$url/preview", $payload)->assertOk()->assertJsonPath('data.blocking', 1);
        $this->postJson($url, $payload)->assertUnprocessable();
        self::assertSame(1, DB::connection($db)->table('gestion_staff')->count());
        DB::connection($db)->table('gestion_installations')->update(['school_uuid' => (string) Str::uuid()]);
        $this->postJson("$url/preview", $payload)->assertForbidden();
    }

    public function test_staff_registration_key_retries_without_duplicate_person_and_rejects_changes(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $admin);
        $url = "/api/v1/catalog/schools/{$school->uuid}/directory/staff";
        $payload = ['registration_key' => (string) Str::ulid(), 'given_names' => 'Persona', 'positions' => ['Director']];
        $this->actingAs($admin)->postJson($url, $payload)->assertCreated();
        $this->postJson($url, $payload)->assertCreated();
        $this->postJson($url, [...$payload, 'given_names' => 'Otra'])->assertUnprocessable();
        self::assertSame(1, DB::connection($db)->table('gestion_people')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_staff')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_staff_positions')->count());
        DB::purge($db);
    }

    public function test_positions_are_school_scoped_and_updated_with_the_staff_record(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $other = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $otherAdmin = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $admin);
        $otherDb = $this->prepareSchool($other, $otherAdmin);
        $url = "/api/v1/catalog/schools/{$school->uuid}/directory/staff";
        $key = $this->actingAs($admin)->postJson($url, [
            'given_names' => 'Persona', 'positions' => [' Director ', 'Jefe de UTP'],
        ])->assertCreated()->json('data.staff_key');
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.positions', ['Director', 'Jefe de UTP']);
        $this->putJson("{$url}/{$key}", ['given_names' => 'Persona editada'])->assertOk();
        self::assertSame(2, DB::connection($db)->table('gestion_staff_positions')->where('staff_key', $key)->count());
        $this->putJson("{$url}/{$key}", ['given_names' => 'Persona', 'positions' => ['Director', ' director ']])->assertUnprocessable();
        $this->actingAs($otherAdmin)->putJson("{$url}/{$key}", ['given_names' => 'Otro', 'positions' => []])->assertForbidden();
        self::assertSame(0, DB::connection($otherDb)->table('gestion_staff_positions')->count());
        $this->actingAs($admin)->putJson("{$url}/{$key}", ['given_names' => 'Persona', 'positions' => []])->assertOk();
        self::assertSame(0, DB::connection($db)->table('gestion_staff_positions')->count());
        DB::purge($db);
        DB::purge($otherDb);
    }

    public function test_failed_email_does_not_create_an_account_or_a_usable_invitation(): void
    {
        (require database_path('migrations/2026_11_14_131010_create_school_invitations_table.php'))->up();
        (require database_path('migrations/2026_11_17_204558_add_staff_link_to_school_invitations_table.php'))->up();
        config(['mail.transactional_enabled' => true, 'mail.default' => 'smtp', 'app.frontend_url' => 'https://example.test/inicio/']);
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $admin);
        $plugin = DB::table('platform_modules')->insertGetId(['module_key' => 'school-users', 'name' => 'Usuarios', 'category' => 'foundation', 'description' => 'Usuarios', 'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'school-users', 'platform_module_id' => $plugin, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        $directory = "/api/v1/catalog/schools/{$school->uuid}/directory/staff";
        $url = "/api/v1/catalog/schools/{$school->uuid}/school-users";
        $staff = $this->actingAs($admin)->postJson($directory, ['given_names' => 'Persona', 'positions' => ['Director']])->assertCreated()->json('data.staff_key');
        Mail::shouldReceive('to')->twice()->andReturnSelf();
        $attempts = 0;
        Mail::shouldReceive('send')->twice()->andReturnUsing(function () use (&$attempts): void {
            if (++$attempts === 1) {
                throw new \RuntimeException('simulated failure');
            }
        });
        $invite = ['name' => 'Persona', 'email' => 'persona@example.test', 'roles' => ['school_management'], 'staff_key' => $staff];
        $this->postJson("$url/invitations", $invite)->assertStatus(503);
        $this->assertDatabaseHas('school_invitations', ['school_id' => $school->id, 'status' => 'failed']);
        $this->assertDatabaseMissing('users', ['email' => 'persona@example.test']);
        $this->getJson("$url/staff")->assertOk()->assertJsonPath('data.0.invitation_status', 'failed');
        $this->postJson("$url/invitations", $invite)->assertCreated();
        $this->getJson("$url/staff")->assertOk()->assertJsonPath('data.0.invitation_status', 'pending');
        self::assertSame(1, DB::connection($db)->table('gestion_staff')->count());
        DB::table('school_invitations')->where('staff_key', $staff)->where('status', 'pending')->update(['expires_at' => now()->subMinute()]);
        $this->getJson("$url/staff")->assertOk()->assertJsonPath('data.0.invitation_status', 'expired');
        DB::purge($db);
    }

    public function test_school_admin_invites_leadership_with_one_use_token_and_school_isolation(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        (require database_path('migrations/2026_11_14_131010_create_school_invitations_table.php'))->up();
        (require database_path('migrations/2026_11_17_204558_add_staff_link_to_school_invitations_table.php'))->up();
        config(['mail.transactional_enabled' => true, 'mail.default' => 'smtp', 'app.frontend_url' => 'https://example.test/inicio/']);
        $school = School::factory()->create(['status' => 'active']);
        $other = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $admin);
        $otherDb = $this->prepareSchool($other, $outsider);
        $plugin = DB::table('platform_modules')->insertGetId(['module_key' => 'school-users', 'name' => 'Usuarios', 'category' => 'foundation', 'description' => 'Usuarios', 'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'school-users', 'platform_module_id' => $plugin, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        $body = '';
        Mail::shouldReceive('to')->twice()->andReturnSelf();
        Mail::shouldReceive('send')->twice()->andReturnUsing(function (SchoolInvitationMail $mail) use (&$body): void {
            $body = $mail->invitationUrl;
        });
        $url = "/api/v1/catalog/schools/{$school->uuid}/school-users/invitations";
        $staffKey = $this->actingAs($admin)->postJson("/api/v1/catalog/schools/{$school->uuid}/directory/staff", ['given_names' => 'Persona'])->assertCreated()->json('data.staff_key');
        $payload = ['name' => 'Persona', 'email' => 'persona@example.test', 'roles' => ['school_leadership', 'school_management', 'asipro'], 'staff_key' => $staffKey];
        $this->actingAs($outsider)->postJson($url, $payload)->assertForbidden();
        $this->actingAs($admin)->postJson($url, [...$payload, 'staff_key' => (string) Str::ulid()])->assertUnprocessable();
        $this->actingAs($admin)->postJson($url, [...$payload, 'roles' => ['school_admin']])->assertUnprocessable();
        $existing = User::factory()->create();
        $this->postJson($url, [...$payload, 'email' => $existing->email])->assertStatus(409);
        $this->postJson($url, $payload)->assertCreated();
        self::assertSame(1, preg_match('/#invitation=([a-f0-9]{64})/', $body, $matches));
        $token = $matches[1];
        $this->assertDatabaseMissing('school_invitations', ['token_hash' => $token]);
        $accept = ['token' => $token, 'password' => 'Segura!12345678', 'password_confirmation' => 'Segura!12345678'];
        DB::table('school_invitations')->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/catalog/school-invitations/accept', $accept)->assertUnprocessable();
        DB::table('school_invitations')->update(['expires_at' => now()->addHour()]);
        DB::table('school_modules')->where('school_id', $school->id)->where('module_key', 'school-users')->update(['is_enabled' => false]);
        $this->postJson('/api/v1/catalog/school-invitations/accept', $accept)->assertUnprocessable();
        DB::table('school_modules')->where('school_id', $school->id)->where('module_key', 'school-users')->update(['is_enabled' => true]);
        DB::table('school_memberships')->where('school_id', $school->id)->where('user_id', $admin->id)->update(['status' => 'suspended']);
        $this->postJson('/api/v1/catalog/school-invitations/accept', $accept)->assertUnprocessable();
        DB::table('school_memberships')->where('school_id', $school->id)->where('user_id', $admin->id)->update(['status' => 'active']);
        $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson('/api/v1/catalog/school-invitations/accept', $accept)->assertStatus(503);
        $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
        self::assertNull(DB::connection($db)->table('gestion_staff')->where('staff_key', $staffKey)->value('platform_user_uuid'));
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        Schema::rename('audit_events', 'audit_events_saved');
        $this->postJson('/api/v1/catalog/school-invitations/accept', $accept)->assertStatus(503);
        $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
        self::assertNotNull(DB::connection($db)->table('gestion_staff')->where('staff_key', $staffKey)->value('platform_user_uuid'));
        $this->actingAs($admin)->getJson("/api/v1/catalog/schools/{$school->uuid}/school-users/staff")
            ->assertOk()->assertJsonPath('data.0.platform_user_uuid', null);
        Schema::rename('audit_events_saved', 'audit_events');
        $this->actingAs($admin)->postJson($url, $payload)->assertCreated();
        self::assertSame(1, preg_match('/#invitation=([a-f0-9]{64})/', $body, $matches));
        $accept['token'] = $matches[1];
        $this->postJson('/api/v1/catalog/school-invitations/accept', $accept)->assertOk();
        $this->postJson('/api/v1/catalog/school-invitations/accept', $accept)->assertUnprocessable();
        $newUser = User::query()->where('email', $payload['email'])->firstOrFail();
        self::assertSame($newUser->uuid, DB::connection($db)->table('gestion_staff')->where('staff_key', $staffKey)->value('platform_user_uuid'));
        $membership = DB::table('school_memberships')->where('user_id', $newUser->id)->first();
        self::assertSame($school->id, $membership->school_id);
        self::assertSame(['asipro', 'school_leadership', 'school_management'], DB::table('school_membership_roles')->where('membership_id', $membership->id)->orderBy('role_key')->pluck('role_key')->all());
        $this->flushSession()->postJson('/api/v1/catalog/login', ['email' => $payload['email'], 'password' => $accept['password']])->assertOk();
        $this->getJson('/api/v1/catalog/me/schools')->assertOk()->assertJsonCount(0, 'data.0.modules');
        DB::purge($db);
        DB::purge($otherDb);
    }

    public function test_plugin_preflight_checks_catalog_schema_and_required_indexes_without_writes(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $user = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $user);
        $this->artisan('school:verify-plugins', ['--expected-database' => 'otra'])->assertFailed();
        $this->artisan('school:verify-plugins', ['--expected-database' => ':memory:'])->assertSuccessful();
        $this->artisan('school:verify-plugins', ['--expected-database' => ':memory:', '--positions' => true])->assertSuccessful();
        Schema::connection($db)->drop('gestion_staff_positions');
        $this->artisan('school:verify-plugins', ['--expected-database' => ':memory:', '--positions' => true])->assertFailed();
        self::assertSame(0, DB::connection($db)->table('gestion_people')->count());
        Schema::connection($db)->table('gestion_people', fn (Blueprint $table) => $table->dropColumn('email'));
        $this->artisan('school:verify-plugins', ['--expected-database' => ':memory:'])->assertFailed();
        DB::purge($db);
    }

    public function test_teacher_can_open_school_shell_but_receives_no_ungranted_modules(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $teacher = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $teacher);
        DB::table('school_membership_roles')->update(['role_key' => 'teacher']);
        $this->actingAs($teacher)->getJson('/api/v1/catalog/me/schools')
            ->assertOk()->assertJsonPath('data.0.uuid', $school->uuid)->assertJsonCount(0, 'data.0.modules');
        $this->getJson("/api/v1/catalog/schools/{$school->uuid}/directory/staff")->assertForbidden();
        DB::table('school_membership_roles')->update(['role_key' => 'asipro']);
        $this->getJson('/api/v1/catalog/me/schools')->assertOk()->assertJsonPath('data.0.uuid', $school->uuid)->assertJsonCount(0, 'data.0.modules');
        $this->getJson("/api/v1/catalog/schools/{$school->uuid}/directory/staff")->assertForbidden();
        DB::purge($db);
    }

    public function test_staff_contact_and_document_are_validated_and_stay_in_school(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $user = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $user);
        $url = "/api/v1/catalog/schools/{$school->uuid}/directory/staff";
        $this->actingAs($user);
        $payload = ['given_names' => 'Persona', 'document_type' => 'rut', 'document_number' => '12.345.678-5', 'email' => 'persona@example.test', 'phone' => '+56 2 1234 5678', 'birth_date' => '1990-01-01'];
        $key = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.document_number', '12345678-5')->json('data.staff_key');
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.email', 'persona@example.test');
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('document_number');
        DB::connection($db)->table('gestion_people')->update(['document_number' => '012.345.678-5']);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('document_number');
        $this->putJson("$url/$key", ['given_names' => 'Actualizado'])->assertOk();
        self::assertSame('persona@example.test', DB::connection($db)->table('gestion_people')->value('email'));
        $this->postJson($url, ['given_names' => 'Otra', 'document_type' => 'rut', 'document_number' => '12345678-0'])->assertUnprocessable();
        $this->postJson($url, ['given_names' => 'Otra', 'document_type' => 'rut', 'document_number' => 'abc12345678-5'])->assertUnprocessable();
        self::assertSame(1, DB::connection($db)->table('gestion_people')->count());
        DB::purge($db);
    }

    public function test_school_users_link_existing_membership_without_cross_school_access(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        (require database_path('migrations/2026_11_14_131010_create_school_invitations_table.php'))->up();
        (require database_path('migrations/2026_11_17_204558_add_staff_link_to_school_invitations_table.php'))->up();
        $school = School::factory()->create(['status' => 'active']);
        $otherSchool = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $teacher = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $admin);
        $otherDb = $this->prepareSchool($otherSchool, $outsider);
        $plugin = DB::table('platform_modules')->insertGetId([
            'module_key' => 'school-users', 'name' => 'Usuarios', 'category' => 'foundation', 'description' => 'Usuarios',
            'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'school-users', 'platform_module_id' => $plugin, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        $teacherMembership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $teacher->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $teacherMembership, 'role_key' => 'teacher', 'granted_at' => now()]);
        $directory = "/api/v1/catalog/schools/{$school->uuid}/directory/staff";
        $url = "/api/v1/catalog/schools/{$school->uuid}/school-users";
        $this->actingAs($admin);
        $identity = UserAuthIdentity::factory()->create(['user_id' => $teacher->id, 'provider' => 'google', 'email_encrypted' => 'persona@example.test']);
        UserAuthIdentity::factory()->create(['user_id' => $teacher->id, 'provider' => 'microsoft', 'revoked_at' => now()]);
        $methods = "$url/memberships/{$teacher->uuid}/access-methods";
        $this->getJson($methods)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data.identities')->assertJsonPath('data.identities.0.provider', 'google')
            ->assertJsonPath('data.identities.0.email', 'persona@example.test')
            ->assertJsonMissingPath('data.identities.0.subject_encrypted');
        $this->assertDatabaseHas('audit_events', ['action' => 'school.access_methods_viewed', 'school_id' => $school->id]);
        $this->getJson("$url/memberships/{$outsider->uuid}/access-methods")->assertNotFound();
        $this->actingAs($outsider)->getJson($methods)->assertForbidden();
        $this->actingAs($teacher)->getJson($methods)->assertForbidden();
        $this->actingAs($admin);
        $this->actingAs($outsider)->deleteJson("$methods/{$identity->uuid}")->assertForbidden();
        $this->actingAs($admin)->deleteJson("$url/memberships/{$outsider->uuid}/access-methods/{$identity->uuid}")->assertNotFound();
        $this->deleteJson("$methods/{$identity->uuid}")->assertOk();
        $this->assertNotNull($identity->fresh()->revoked_at);
        $this->assertDatabaseHas('audit_events', ['action' => 'school.identity_link_revoked', 'actor_user_id' => $admin->id, 'school_id' => $school->id, 'target_id' => $identity->uuid]);
        $this->deleteJson("$methods/{$identity->uuid}")->assertNotFound();
        config()->set('identity_links.providers.google.enabled', true);
        $providerService = $this->mock(ExternalIdentityProviderService::class);
        $providerService->shouldReceive('assertProviderReady')->twice()->with('google');
        $oauthState = null;
        $providerService->shouldReceive('redirectForState')->once()->andReturnUsing(function (string $provider, string $state) use (&$oauthState) {
            $oauthState = $state;

            return new RedirectResponse('https://accounts.example.test/authorize');
        });
        $launchUrl = $this->postJson("$methods/google/start")->assertOk()->json('data.redirect_url');
        self::assertStringNotContainsString($oauthState, $launchUrl);
        $this->get($launchUrl)->assertRedirect('https://accounts.example.test/authorize');
        $this->get($launchUrl)->assertNotFound();
        $this->postJson("$methods/google/start")->assertStatus(409);
        $attempt = $this->getJson($methods)->assertOk()->assertJsonCount(1, 'data.attempts')->json('data.attempts.0.uuid');
        $this->assertDatabaseHas('audit_events', ['action' => 'school.identity_link_started', 'actor_user_id' => $admin->id, 'school_id' => $school->id, 'target_id' => $attempt]);
        $secondAdmin = User::factory()->create()->refresh();
        $secondMembership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $secondAdmin->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $secondMembership, 'role_key' => 'school_admin', 'granted_at' => now()]);
        $this->actingAs($secondAdmin)->getJson($methods)->assertOk()->assertJsonCount(0, 'data.attempts');
        $this->postJson("$methods/attempts/$attempt/confirm", ['code' => '12345678'])->assertNotFound();
        $this->deleteJson("$methods/attempts/$attempt")->assertNotFound();
        DB::table('school_membership_roles')->where('membership_id', $secondMembership)->delete();
        DB::table('school_memberships')->where('id', $secondMembership)->delete();
        $this->actingAs($admin);
        $this->postJson("$methods/attempts/$attempt/confirm", ['code' => '12345678'])->assertUnprocessable();
        $this->actingAs($outsider)->postJson("$methods/attempts/$attempt/confirm", ['code' => '12345678'])->assertForbidden();
        $this->actingAs($admin)->postJson("$url/memberships/{$outsider->uuid}/access-methods/attempts/$attempt/confirm", ['code' => '12345678'])->assertNotFound();
        config()->set('mail.transactional_enabled', true);
        Mail::fake();
        $links = app(ExternalIdentityLinkService::class);
        $returned = $links->recordValidatedProviderReturn('google', $oauthState, 'https://accounts.google.com', 'delegated-provider-subject', '127.0.0.1');
        $links->requestEmailConfirmation($teacher, $returned, 'verified@example.test', '127.0.0.1');
        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function (VerificationCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('verified@example.test');
        });
        $this->postJson("$methods/attempts/$attempt/confirm", ['code' => $code])->assertOk();
        $this->getJson($methods)->assertOk()->assertJsonCount(1, 'data.identities')->assertJsonPath('data.identities.0.email', 'verified@example.test')->assertJsonCount(0, 'data.attempts');
        $this->assertDatabaseHas('audit_events', ['action' => 'auth.identity_link_confirmed', 'actor_user_id' => $admin->id, 'school_id' => $school->id]);
        $cancelAttempt = $links->start($teacher, 'google')['attempt'];
        app(CatalogAudit::class)->record('school.identity_link_started', $admin->id, $school->id, 'user_identity_link_attempt', $cancelAttempt->uuid);
        $this->deleteJson("$methods/attempts/{$cancelAttempt->uuid}")->assertOk();
        self::assertSame('cancelled', $cancelAttempt->fresh()->status);
        $this->assertDatabaseHas('audit_events', ['action' => 'auth.identity_link_cancelled', 'actor_user_id' => $admin->id, 'school_id' => $school->id, 'target_id' => $cancelAttempt->uuid]);
        $this->actingAs($admin);
        $first = $this->postJson($directory, ['given_names' => 'Persona', 'positions' => ['Director', 'Docente']])->assertCreated()->json('data.staff_key');
        $second = $this->postJson($directory, ['given_names' => 'Otra'])->assertCreated()->json('data.staff_key');
        $this->getJson("$url/memberships")->assertOk()->assertJsonCount(2, 'data')->assertJsonMissing(['uuid' => $outsider->uuid]);
        $this->putJson("$url/memberships/{$teacher->uuid}", ['status' => 'active', 'roles' => ['teacher', 'school_leadership']])->assertOk();
        $this->putJson("$url/memberships/{$teacher->uuid}", ['status' => 'active', 'roles' => ['school_admin']])->assertForbidden();
        $this->putJson("$url/memberships/{$teacher->uuid}", ['status' => 'active', 'roles' => ['teacher', 'health_records']])->assertForbidden();
        $this->putJson("$url/memberships/{$teacher->uuid}", ['status' => 'active', 'roles' => ['teacher', 'pie_health_records']])->assertForbidden();
        $this->putJson("$url/memberships/{$teacher->uuid}", ['status' => 'active', 'roles' => ['teacher', 'enrollment_declarations']])->assertForbidden();
        $this->putJson("$url/memberships/{$admin->uuid}", ['status' => 'active', 'roles' => ['teacher']])->assertForbidden();
        $this->putJson("$url/memberships/{$admin->uuid}", ['status' => 'suspended', 'roles' => ['school_admin']])->assertForbidden();
        $this->putJson("$url/memberships/{$outsider->uuid}", ['status' => 'active', 'roles' => ['teacher']])->assertNotFound();
        $this->putJson("$url/staff/$first/account", ['user_uuid' => $outsider->uuid])->assertUnprocessable();
        DB::connection($db)->table('gestion_staff')->where('staff_key', $first)->update(['platform_user_uuid' => $outsider->uuid]);
        $this->getJson("$url/staff")->assertOk()->assertJsonMissing(['platform_user_uuid' => $outsider->uuid]);
        DB::connection($db)->table('gestion_staff')->where('staff_key', $first)->update(['platform_user_uuid' => null]);
        $this->putJson("$url/staff/$first/account", ['user_uuid' => $admin->uuid])->assertOk();
        $this->getJson("$url/staff")->assertOk()->assertJsonPath('data.1.platform_user_uuid', $admin->uuid);
        $this->getJson("$url/staff?position=Docente&role=school_admin")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.staff_key', $first)
            ->assertJsonPath('data.0.positions', ['Director', 'Docente']);
        $this->getJson("$url/staff?position=Docente&role=teacher")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$url/staff?category=directivos")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.staff_key', $first);
        $this->getJson("$url/staff?category=docentes")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.staff_key', $first);
        $this->getJson("$url/staff?category=otros")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.staff_key', $second);
        $this->getJson("$url/staff?category=desconocida")->assertUnprocessable();
        $this->getJson("$url/staff?role=unknown")->assertUnprocessable();
        $this->actingAs($outsider)->getJson("$url/staff?position=Docente")->assertForbidden();
        $this->actingAs($admin);
        $this->getJson("$url/memberships?user_uuid={$teacher->uuid}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $teacher->uuid);
        $this->getJson("$url/memberships?user_uuid={$outsider->uuid}")->assertOk()->assertJsonCount(0, 'data');
        for ($i = 0; $i < 21; $i++) {
            $this->postJson($directory, ['given_names' => sprintf('A%02d', $i)])->assertCreated();
        }
        $this->getJson("$url/staff?position=Docente")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.staff_key', $first);
        $this->putJson("$url/staff/$second/account", ['user_uuid' => $admin->uuid])->assertStatus(409);
        $this->putJson("$url/staff/$first/account", ['user_uuid' => null])->assertOk();
        self::assertNull(DB::connection($db)->table('gestion_staff')->where('staff_key', $first)->value('platform_user_uuid'));
        self::assertSame(25, DB::connection($db)->table('gestion_audit_events')->count());
        self::assertSame(0, DB::connection($otherDb)->table('gestion_staff')->count());
        DB::table('school_modules')->where('school_id', $school->id)->where('module_key', 'directory')->update(['is_enabled' => false]);
        $this->getJson($methods)->assertForbidden();
        $this->getJson('/api/v1/catalog/me/schools')->assertOk()->assertJsonCount(0, 'data.0.modules');
        $this->getJson("$url/memberships")->assertForbidden();
        DB::table('school_modules')->where('school_id', $school->id)->where('module_key', 'directory')->update(['is_enabled' => true]);
        DB::table('school_modules')->where('module_key', 'school-users')->update(['is_enabled' => false]);
        $this->getJson($methods)->assertForbidden();
        $this->getJson("$url/memberships")->assertForbidden();
        DB::table('school_modules')->where('module_key', 'school-users')->update(['is_enabled' => true]);
        Schema::connection($db)->drop('gestion_audit_events');
        $this->putJson("$url/staff/$first/account", ['user_uuid' => $admin->uuid])->assertStatus(503);
        self::assertNull(DB::connection($db)->table('gestion_staff')->where('staff_key', $first)->value('platform_user_uuid'));
        DB::statement('DROP TABLE audit_events');
        $this->putJson("$url/memberships/{$teacher->uuid}", ['status' => 'suspended', 'roles' => ['teacher']])->assertStatus(503);
        $this->assertDatabaseHas('school_memberships', ['id' => $teacherMembership, 'status' => 'active']);
        $this->assertDatabaseHas('school_membership_roles', ['membership_id' => $teacherMembership, 'role_key' => 'school_leadership']);
        DB::purge($db);
        DB::purge($otherDb);
    }

    public function test_school_selector_returns_only_authorized_schools_and_their_enabled_modules(): void
    {
        $first = School::factory()->create(['status' => 'active']);
        $second = School::factory()->create(['status' => 'active']);
        $firstAdmin = User::factory()->create()->refresh();
        $secondAdmin = User::factory()->create()->refresh();
        $firstDb = $this->prepareSchool($first, $firstAdmin);
        $secondDb = $this->prepareSchool($second, $secondAdmin);

        $this->getJson('/api/v1/catalog/me/schools')->assertUnauthorized();
        $this->actingAs($firstAdmin)->getJson('/api/v1/catalog/me/schools')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $first->uuid)
            ->assertJsonPath('data.0.code', $first->code)
            ->assertJsonPath('data.0.modules.0.key', 'directory')
            ->assertJsonMissing(['uuid' => $second->uuid]);
        $this->actingAs($this->platformAdmin())->getJson('/api/v1/catalog/me/schools')
            ->assertOk()->assertJsonCount(0, 'data');
        DB::table('school_modules')->where('school_id', $first->id)->update(['is_enabled' => false]);
        $this->actingAs($firstAdmin)->getJson('/api/v1/catalog/me/schools')
            ->assertJsonCount(1, 'data')->assertJsonCount(0, 'data.0.modules');
        DB::table('school_modules')->where('school_id', $first->id)->update(['is_enabled' => true]);
        DB::table('platform_modules')->where('module_key', 'directory')->update(['status' => 'planned']);
        $this->getJson('/api/v1/catalog/me/schools')->assertJsonCount(0, 'data.0.modules');
        DB::table('school_memberships')->where('user_id', $firstAdmin->id)->update(['status' => 'suspended']);
        $this->getJson('/api/v1/catalog/me/schools')->assertJsonCount(0, 'data');
        DB::purge($firstDb);
        DB::purge($secondDb);
    }

    protected function tearDown(): void
    {
        foreach ($this->databaseFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function test_staff_is_scoped_to_the_authorized_school_and_audited(): void
    {
        $first = School::factory()->create(['status' => 'active']);
        $second = School::factory()->create(['status' => 'active']);
        $firstAdmin = User::factory()->create()->refresh();
        $secondAdmin = User::factory()->create()->refresh();
        $firstDb = $this->prepareSchool($first, $firstAdmin);
        $secondDb = $this->prepareSchool($second, $secondAdmin);
        $firstUrl = "/api/v1/catalog/schools/{$first->uuid}/directory/staff";
        $secondUrl = "/api/v1/catalog/schools/{$second->uuid}/directory/staff";

        $this->getJson($firstUrl)->assertUnauthorized();
        $this->actingAs($firstAdmin);
        $response = $this->postJson($firstUrl, ['given_names' => 'Alex', 'paternal_surname' => 'Ejemplo']);
        $response->assertCreated()->assertJsonPath('data.given_names', 'Alex')->assertHeader('Cache-Control', 'no-store, private');
        $key = $response->json('data.staff_key');
        $this->getJson($firstUrl)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.staff_key', $key);
        $this->getJson($secondUrl)->assertForbidden();
        $this->putJson("{$firstUrl}/{$key}", ['given_names' => 'Alex Modificado'])->assertOk();
        self::assertSame('Alex Modificado', DB::connection($firstDb)->table('gestion_people')->value('given_names'));
        self::assertSame(0, DB::connection($secondDb)->table('gestion_people')->count());
        self::assertSame(2, DB::connection($firstDb)->table('gestion_audit_events')->count());
        self::assertSame($firstAdmin->uuid, DB::connection($firstDb)->table('gestion_audit_events')->value('actor_platform_user_uuid'));

        $this->actingAs($secondAdmin)->getJson($secondUrl)->assertOk()->assertJsonPath('total', 0);
        $this->putJson("{$secondUrl}/{$key}", ['given_names' => 'No corresponde'])->assertNotFound();
        self::assertSame(0, DB::connection($secondDb)->table('gestion_audit_events')->count());
        DB::purge($firstDb);
        DB::purge($secondDb);
    }

    public function test_directory_denies_disabled_states_missing_role_and_global_superadmin(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $user = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $user);
        $url = "/api/v1/catalog/schools/{$school->uuid}/directory/staff";
        $this->actingAs($this->platformAdmin())->getJson($url)->assertForbidden();
        $this->actingAs($user)->getJson($url)->assertOk();
        DB::table('schools')->where('id', $school->id)->update(['status' => 'suspended']);
        $this->getJson($url)->assertForbidden();
        DB::table('schools')->where('id', $school->id)->update(['status' => 'active']);
        DB::table('school_databases')->where('school_id', $school->id)->update(['status' => 'pending']);
        $this->getJson($url)->assertStatus(503);
        DB::table('school_databases')->where('school_id', $school->id)->update(['status' => 'ready']);
        DB::table('school_memberships')->where('user_id', $user->id)->update(['status' => 'suspended']);
        $this->getJson($url)->assertForbidden();
        DB::table('school_memberships')->where('user_id', $user->id)->update(['status' => 'active']);
        DB::table('school_membership_roles')->update(['role_key' => 'teacher']);
        $this->getJson($url)->assertForbidden();
        DB::table('school_membership_roles')->update(['role_key' => 'school_admin']);
        DB::table('school_modules')->where('school_id', $school->id)->update(['is_enabled' => false]);
        $this->getJson($url)->assertForbidden();
        DB::table('school_modules')->where('school_id', $school->id)->update(['is_enabled' => true]);
        DB::table('platform_modules')->where('module_key', 'directory')->update(['status' => 'planned']);
        $this->getJson($url)->assertForbidden();
        DB::table('platform_modules')->where('module_key', 'directory')->update(['status' => 'available']);
        DB::table('users')->where('id', $user->id)->update(['status' => 'disabled']);
        $user->refresh();
        $this->getJson($url)->assertForbidden();
        DB::purge($db);
    }

    public function test_validation_and_audit_failure_never_leave_partial_staff(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $user = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $user);
        $url = "/api/v1/catalog/schools/{$school->uuid}/directory/staff";
        $this->actingAs($user)->postJson($url, ['given_names' => '  '])->assertUnprocessable();
        Schema::connection($db)->drop('gestion_audit_events');
        $this->postJson($url, ['given_names' => 'Prueba'])->assertStatus(503);
        self::assertSame(0, DB::connection($db)->table('gestion_people')->count());
        self::assertSame(0, DB::connection($db)->table('gestion_staff')->count());
        DB::purge($db);
    }

    public function test_updating_names_is_rolled_back_when_the_audit_write_fails(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $user = User::factory()->create()->refresh();
        $db = $this->prepareSchool($school, $user);
        $url = "/api/v1/catalog/schools/{$school->uuid}/directory/staff";
        $this->actingAs($user);
        $key = $this->postJson($url, ['given_names' => 'Nombre original', 'positions' => ['Director']])
            ->assertCreated()->json('data.staff_key');

        Schema::connection($db)->drop('gestion_audit_events');
        $this->putJson("{$url}/{$key}", ['given_names' => 'Nombre modificado', 'positions' => ['Docente']])->assertStatus(503);
        self::assertSame('Nombre original', DB::connection($db)->table('gestion_people')->value('given_names'));
        self::assertSame('Director', DB::connection($db)->table('gestion_staff_positions')->value('title'));
        DB::purge($db);
    }

    public function test_guardian_membership_names_follow_only_the_current_school_person(): void
    {
        $first = School::factory()->create(['status' => 'active']);
        $second = School::factory()->create(['status' => 'active']);
        $adminA = User::factory()->create()->refresh();
        $adminB = User::factory()->create()->refresh();
        $guardian = User::factory()->create(['name' => 'Cuenta central'])->refresh();
        $connections = [$this->prepareSchool($first, $adminA), $this->prepareSchool($second, $adminB)];
        $module = DB::table('platform_modules')->insertGetId(['module_key' => 'school-users', 'name' => 'Usuarios', 'category' => 'foundation', 'description' => 'Prueba', 'current_version' => '1', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$first, $second] as $i => $school) {
            DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'school-users', 'platform_module_id' => $module, 'status' => 'enabled', 'is_enabled' => true, 'updated_at' => now()]);
            $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $guardian->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'guardian', 'granted_at' => now()]);
            if ($i === 0) {
                DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'teacher', 'granted_at' => now()]);
            }
            $schema = Schema::connection($connections[$i]);
            $schema->create('gestion_installations', fn (Blueprint $t) => [$t->integer('installation_id'), $t->string('school_uuid')]);
            $schema->create('gestion_guardians', fn (Blueprint $t) => [$t->string('guardian_key'), $t->string('person_key')]);
            $schema->create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_key'), $t->string('platform_user_uuid'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
            $db = DB::connection($connections[$i]);
            $db->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid]);
            $db->table('gestion_people')->insert(['person_key' => 'p', 'given_names' => $i === 0 ? 'Nombre corregido' : 'Nombre de otro colegio']);
            $db->table('gestion_guardians')->insert(['guardian_key' => 'g', 'person_key' => 'p']);
            $db->table('gestion_guardian_account_links')->insert(['guardian_key' => 'g', 'platform_user_uuid' => $guardian->uuid, 'status' => 'active']);
        }
        $this->actingAs($adminA)->getJson("/api/v1/catalog/schools/{$first->uuid}/school-users/memberships?user_uuid={$guardian->uuid}")->assertOk()->assertJsonPath('data.0.name', 'Nombre corregido');
        $this->actingAs($adminB)->getJson("/api/v1/catalog/schools/{$second->uuid}/school-users/memberships?user_uuid={$guardian->uuid}")->assertOk()->assertJsonPath('data.0.name', 'Nombre de otro colegio');
        self::assertSame('Cuenta central', $guardian->fresh()->name);
    }

    private function prepareSchool(School $school, User $admin): string
    {
        $file = tempnam(storage_path('framework'), 'directory-test-');
        self::assertIsString($file);
        $this->databaseFiles[] = $file;
        $connection = 'directory_fixture_'.$school->id;
        config(['school-databases.allowed_drivers' => ['sqlite']]);
        config(["database.connections.{$connection}" => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
        Schema::connection($connection)->create('gestion_people', function (Blueprint $table): void {
            $table->string('person_key')->primary();
            $table->string('document_type')->nullable();
            $table->string('document_number')->nullable();
            $table->string('given_names');
            $table->string('paternal_surname')->nullable();
            $table->string('maternal_surname')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
            $table->unique(['document_type', 'document_number']);
        });
        Schema::connection($connection)->create('gestion_staff', function (Blueprint $table): void {
            $table->string('staff_key')->primary();
            $table->string('person_key')->unique();
            $table->uuid('platform_user_uuid')->nullable()->unique();
            $table->string('employment_status');
            $table->timestamps();
        });
        Schema::connection($connection)->create('gestion_staff_positions', function (Blueprint $table): void {
            $table->string('position_key')->primary();
            $table->string('staff_key');
            $table->string('title', 120);
            $table->timestamps();
            $table->unique(['staff_key', 'title']);
        });
        Schema::connection($connection)->create('gestion_audit_events', function (Blueprint $table): void {
            $table->string('audit_event_key')->primary();
            $table->uuid('actor_platform_user_uuid');
            $table->string('actor_staff_key')->nullable();
            $table->string('action');
            $table->string('target_type');
            $table->string('target_key');
            $table->text('metadata_json')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at');
        });
        $id = DB::table('school_databases')->insertGetId([
            'school_id' => $school->id, 'purpose' => 'gestion', 'connection_key' => $connection,
            'database_name' => $file, 'status' => 'ready', 'created_at' => now(), 'updated_at' => now(),
        ]);
        SchoolDatabaseCredential::query()->create(['school_database_id' => $id, 'connection_configuration' => [
            'driver' => 'sqlite', 'host' => 'localhost', 'port' => 3306, 'username' => 'test', 'password' => 'test',
        ]]);
        $membership = DB::table('school_memberships')->insertGetId([
            'school_id' => $school->id, 'user_id' => $admin->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'school_admin', 'granted_at' => now()]);
        $module = DB::table('platform_modules')->where('module_key', 'directory')->value('id');
        if ($module === null) {
            $module = DB::table('platform_modules')->insertGetId([
                'module_key' => 'directory', 'name' => 'Directorio', 'category' => 'foundation', 'description' => 'Prueba',
                'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('school_modules')->insert([
            'school_id' => $school->id, 'module_key' => 'directory', 'platform_module_id' => $module,
            'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now(),
        ]);

        return $connection;
    }
}
