<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\CatalogTestCase;

class SchoolInstitutionalProfileTest extends CatalogTestCase
{
    public function test_logos_are_versioned_private_and_isolated_by_school(): void
    {
        Storage::fake('local');
        (require database_path('migrations/2026_12_02_170000_create_school_institutional_logos_table.php'))->up();
        $admin = $this->platformAdmin();
        $first = School::factory()->create();
        $second = School::factory()->create();
        $makeImage = fn () => new UploadedFile(base_path('resources/mail-assets/logo-mateo.png'), 'logo.png', 'image/png', null, true);
        $firstUrl = "/api/v1/catalog/schools/{$first->uuid}/institutional-logo";
        $secondUrl = "/api/v1/catalog/schools/{$second->uuid}/institutional-logo";
        $this->actingAs($admin)->get($firstUrl)->assertNoContent();
        $this->actingAs($admin)->post($firstUrl, ['image' => $makeImage()])->assertCreated();
        $this->actingAs($admin)->post($firstUrl, ['image' => $makeImage()])->assertCreated();
        $this->actingAs($admin)->get($firstUrl)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($admin)->get($secondUrl)->assertNoContent();
        $this->actingAs($admin)->post($secondUrl, ['image' => UploadedFile::fake()->createWithContent('logo.svg', '<svg></svg>')])->assertUnprocessable();
        $this->actingAs($admin)->post($secondUrl, ['image' => UploadedFile::fake()->image('logo-b.png', 10, 10)])->assertCreated();
        self::assertSame(2, DB::table('school_institutional_logos')->where('school_id', $first->id)->count());
        self::assertSame(1, DB::table('school_institutional_logos')->where('school_id', $second->id)->count());
        $firstLogo = DB::table('school_institutional_logos')->where('school_id', $first->id)->orderByDesc('id')->first();
        $secondLogo = DB::table('school_institutional_logos')->where('school_id', $second->id)->first();
        self::assertNotSame($firstLogo->sha256, $secondLogo->sha256);
        self::assertSame(Storage::disk('local')->get($firstLogo->storage_path), $this->actingAs($admin)->get($firstUrl)->streamedContent());
        self::assertSame(Storage::disk('local')->get($secondLogo->storage_path), $this->actingAs($admin)->get($secondUrl)->streamedContent());
        self::assertSame(2, DB::table('audit_events')->where('school_id', $first->id)->where('action', 'school.institutional_logo.uploaded')->count());
        foreach (DB::table('school_institutional_logos')->where('school_id', $first->id)->get() as $logo) {
            Storage::disk('local')->assertExists($logo->storage_path);
            self::assertStringStartsWith('institutional-logos/'.$first->uuid.'/', $logo->storage_path);
        }
        $this->actingAs(User::factory()->create())->get($firstUrl)->assertForbidden();
        $this->actingAs(User::factory()->create())->post($secondUrl, ['image' => $makeImage()])->assertForbidden();
    }

    public function test_failed_logo_audit_does_not_leave_a_database_row_or_file(): void
    {
        Storage::fake('local');
        (require database_path('migrations/2026_12_02_170000_create_school_institutional_logos_table.php'))->up();
        $school = School::factory()->create();
        $admin = $this->platformAdmin();
        DB::unprepared("CREATE TRIGGER fail_logo_audit BEFORE INSERT ON audit_events BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $image = new UploadedFile(base_path('resources/mail-assets/logo-mateo.png'), 'logo.png', 'image/png', null, true);
        $this->actingAs($admin)->post("/api/v1/catalog/schools/{$school->uuid}/institutional-logo", ['image' => $image])->assertStatus(500);
        self::assertSame(0, DB::table('school_institutional_logos')->count());
        self::assertSame([], Storage::disk('local')->allFiles('institutional-logos/'.$school->uuid));
    }

    public function test_school_catalog_includes_only_each_schools_commune_when_available(): void
    {
        $admin = $this->platformAdmin();
        $first = School::factory()->create(['name' => 'Colegio A']);
        $second = School::factory()->create(['name' => 'Colegio B']);
        $first->institutionalProfile()->create(['commune' => 'Santiago', 'maintainer_rut' => '12345678-5']);

        $response = $this->actingAs($admin)->getJson('/api/v1/catalog/schools');

        $response->assertOk()
            ->assertJsonPath('data.0.uuid', $first->uuid)
            ->assertJsonPath('data.0.commune', 'Santiago')
            ->assertJsonPath('data.1.uuid', $second->uuid)
            ->assertJsonPath('data.1.commune', null)
            ->assertJsonMissing(['maintainer_rut' => '12345678-5']);
    }

    public function test_platform_superadmin_can_store_a_chilean_institutional_profile(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();

        $response = $this->actingAs($admin)->putJson(
            "/api/v1/catalog/schools/{$school->uuid}/institutional-profile",
            [
                'dependency' => 'particular_subvencionado',
                'maintainer_name' => 'Fundación Educacional Ejemplo',
                'maintainer_type' => 'fundacion',
                'maintainer_rut' => '12.345.678-5',
                'region_code' => 'CL-RM',
                'commune' => 'Santiago',
                'address_line' => 'Avenida Ejemplo',
                'address_number' => '1234',
                'address_complement' => 'Oficina 4',
                'phone' => '+56 9 1234 5678',
                'contact_email' => 'contacto@ejemplo.cl',
                'website_url' => 'https://ejemplo.cl',
            ],
        );

        $response
            ->assertOk()
            ->assertJsonPath('data.maintainer_rut', '12345678-5')
            ->assertJsonPath('data.region_code', 'CL-RM')
            ->assertJsonFragment([
                'value' => 'CL-RM',
                'label' => 'Metropolitana de Santiago',
            ]);

        $this->assertDatabaseHas('school_institutional_profiles', [
            'school_id' => $school->id,
            'dependency' => 'particular_subvencionado',
            'maintainer_rut' => '12345678-5',
            'commune' => 'Santiago',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'school_id' => $school->id,
            'actor_user_id' => $admin->id,
            'action' => 'school.institutional_profile.updated',
        ]);
    }

    public function test_it_rejects_an_invalid_chilean_maintainer_rut(): void
    {
        $admin = $this->platformAdmin();
        $school = School::factory()->create();

        $this->actingAs($admin)
            ->putJson("/api/v1/catalog/schools/{$school->uuid}/institutional-profile", [
                'maintainer_rut' => '12.345.678-4',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('maintainer_rut');

        $this->assertDatabaseMissing('school_institutional_profiles', [
            'school_id' => $school->id,
        ]);
    }

    public function test_only_a_platform_superadmin_can_update_a_school_profile(): void
    {
        $school = School::factory()->create();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->putJson("/api/v1/catalog/schools/{$school->uuid}/institutional-profile", [
                'commune' => 'Santiago',
            ])
            ->assertForbidden();
    }
}
