<?php

namespace Tests\Feature;

use App\Documents\CertificateInstitutionalResources;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\CatalogTestCase;

class SchoolInstitutionalRolesTest extends CatalogTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Schema::create('school_institutional_roles', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('school_id');
            $t->uuid('role_uuid')->unique();
            $t->string('role_key');
            $t->timestamp('created_at');
            $t->foreignId('created_by');
            $t->unique(['school_id', 'role_key']);
            $t->unique(['school_id', 'id']);
        });
        Schema::create('school_institutional_role_assets', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('school_id');
            $t->foreignId('role_id');
            $t->uuid('asset_uuid')->unique();
            $t->string('kind');
            $t->string('storage_path');
            $t->string('content_type');
            $t->unsignedInteger('byte_size');
            $t->unsignedInteger('width');
            $t->unsignedInteger('height');
            $t->string('sha256');
            $t->foreignId('uploaded_by');
            $t->timestamp('created_at');
            $t->unique(['school_id', 'role_id', 'id']);
            $t->foreign(['school_id', 'role_id'])->references(['school_id', 'id'])->on('school_institutional_roles');
        });
        Schema::create('school_institutional_role_revisions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('school_id');
            $t->foreignId('role_id');
            $t->unsignedInteger('revision_number');
            $t->string('role_title');
            $t->string('person_name')->nullable();
            $t->unsignedBigInteger('signature_asset_id')->nullable();
            $t->unsignedBigInteger('stamp_asset_id')->nullable();
            $t->boolean('is_active');
            $t->foreignId('created_by');
            $t->timestamp('created_at');
            $t->unique(['role_id', 'revision_number']);
            $t->foreign(['school_id', 'role_id'])->references(['school_id', 'id'])->on('school_institutional_roles');
            $t->foreign(['school_id', 'role_id', 'signature_asset_id'])->references(['school_id', 'role_id', 'id'])->on('school_institutional_role_assets');
            $t->foreign(['school_id', 'role_id', 'stamp_asset_id'])->references(['school_id', 'role_id', 'id'])->on('school_institutional_role_assets');
        });
    }

    public function test_certificate_resources_use_only_the_schools_current_direction_revision(): void
    {
        Schema::create('school_institutional_logos', fn (Blueprint $t) => [$t->id(), $t->foreignId('school_id'), $t->string('storage_path')]);
        $admin = $this->platformAdmin();
        $school = School::factory()->create(['rbd' => '123']);
        $other = School::factory()->create(['rbd' => '456']);
        DB::table('school_institutional_profiles')->insert(['school_id' => $school->id, 'commune' => 'Comuna']);
        Storage::disk('local')->put('logo.png', 'logo');
        DB::table('school_institutional_logos')->insert(['school_id' => $school->id, 'storage_path' => 'logo.png']);
        $base = "/api/v1/catalog/schools/{$school->uuid}/institutional-roles/direction";
        $this->actingAs($admin)->putJson($base, ['role_title' => 'Directora', 'person_name' => 'Persona uno', 'is_active' => true, 'revision_number' => 0])->assertOk();
        $this->post("$base/assets/signature", ['image' => UploadedFile::fake()->image('firma.png'), 'revision_number' => 1])->assertCreated();
        $this->post("$base/assets/stamp", ['image' => UploadedFile::fake()->image('timbre.png'), 'revision_number' => 2])->assertCreated();
        $resources = app(CertificateInstitutionalResources::class)->forSchool($school);
        self::assertSame('Persona uno', $resources['school']['person_name']);
        self::assertSame(3, $resources['role_revision']);
        self::assertFileExists($resources['images']['stamp']);
        try {
            app(CertificateInstitutionalResources::class)->forSchool($other);
            self::fail('No debe utilizar recursos de otro colegio.');
        } catch (ValidationException) {
            self::assertTrue(true);
        }
        $this->putJson($base, ['role_title' => 'Directora', 'person_name' => 'Persona dos', 'is_active' => true, 'revision_number' => 3])->assertOk();
        $this->expectException(ValidationException::class);
        app(CertificateInstitutionalResources::class)->forSchool($school);
    }

    public function test_assets_are_versioned_scoped_audited_and_cleared_when_person_changes(): void
    {
        $admin = $this->platformAdmin();
        $first = School::factory()->create();
        $second = School::factory()->create();
        $base = "/api/v1/catalog/schools/{$first->uuid}/institutional-roles";
        $other = "/api/v1/catalog/schools/{$second->uuid}/institutional-roles";
        $this->actingAs($admin)->putJson("$base/direction", ['role_title' => 'Dirección', 'person_name' => 'Persona uno', 'is_active' => true, 'revision_number' => 0])->assertOk()->assertJsonPath('data.revision_number', 1);
        $this->actingAs($admin)->post("$base/direction/assets/signature", ['image' => UploadedFile::fake()->image('firma.png'), 'revision_number' => 1])->assertCreated()->assertJsonPath('data.has_signature', true);
        $this->actingAs($admin)->post("$base/direction/assets/stamp", ['image' => UploadedFile::fake()->image('timbre.png'), 'revision_number' => 2])->assertCreated()->assertJsonPath('data.has_stamp', true);
        $this->actingAs($admin)->get("$base/direction/assets/signature")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($admin)->get("$other/direction/assets/signature")->assertNotFound();
        $this->actingAs($admin)->deleteJson("$base/direction/assets/stamp", ['revision_number' => 3])->assertOk()->assertJsonPath('data.has_stamp', false);
        $this->actingAs($admin)->putJson("$base/direction", ['role_title' => 'Dirección', 'person_name' => 'Persona dos', 'is_active' => true, 'revision_number' => 1])->assertStatus(409);
        $this->actingAs($admin)->putJson("$base/direction", ['role_title' => 'Dirección', 'person_name' => 'Persona dos', 'is_active' => true, 'revision_number' => 4])->assertOk()->assertJsonPath('data.has_signature', false)->assertJsonPath('data.has_stamp', false);
        $this->actingAs($admin)->get("$base/direction/assets/signature")->assertNoContent();
        self::assertSame(5, DB::table('school_institutional_role_revisions')->count());
        self::assertSame(2, DB::table('school_institutional_role_assets')->count());
        self::assertSame(1, DB::table('audit_events')->where('action', 'school.institutional_role.asset_viewed')->count());
        self::assertCount(2, Storage::disk('local')->allFiles('institutional-role-assets/'.$first->uuid));
        $this->actingAs(User::factory()->create())->getJson($base)->assertForbidden();
        $this->actingAs(User::factory()->create())->post("$base/direction/assets/stamp", ['image' => UploadedFile::fake()->image('x.png'), 'revision_number' => 4])->assertForbidden();
    }

    public function test_validation_and_audit_failure_do_not_leave_files(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();
        $base = "/api/v1/catalog/schools/{$school->uuid}/institutional-roles";
        $this->actingAs($admin)->putJson("$base/utp", ['role_title' => 'UTP', 'person_name' => null, 'is_active' => true, 'revision_number' => 0])->assertOk();
        $this->actingAs($admin)->post("$base/utp/assets/signature", ['image' => UploadedFile::fake()->image('x.png'), 'revision_number' => 1])->assertStatus(422);
        $this->actingAs($admin)->post("$base/utp/assets/stamp", ['image' => UploadedFile::fake()->createWithContent('x.svg', '<svg></svg>'), 'revision_number' => 1])->assertUnprocessable();
        $this->actingAs($admin)->post("$base/utp/assets/other", ['image' => UploadedFile::fake()->image('x.png'), 'revision_number' => 1])->assertNotFound();
        self::assertSame([], Storage::disk('local')->allFiles('institutional-role-assets/'.$school->uuid));
        DB::unprepared("CREATE TRIGGER fail_role_audit BEFORE INSERT ON audit_events BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $this->actingAs($admin)->post("$base/utp/assets/stamp", ['image' => UploadedFile::fake()->image('x.png'), 'revision_number' => 1])->assertStatus(500);
        self::assertSame(0, DB::table('school_institutional_role_assets')->count());
        self::assertSame(1, DB::table('school_institutional_role_revisions')->count());
        self::assertSame([], Storage::disk('local')->allFiles('institutional-role-assets/'.$school->uuid));
    }
}
