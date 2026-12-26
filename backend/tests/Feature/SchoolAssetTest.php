<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\CatalogTestCase;

class SchoolAssetTest extends CatalogTestCase
{
    public function test_images_are_private_and_bound_to_the_user_and_school(): void
    {
        Storage::fake('local');
        $migration = require database_path('migrations/2026_11_09_184601_create_school_user_assets_table.php');
        $migration->up();
        Schema::create('school_user_dashboard_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id');
            $table->foreignId('user_id');
            $table->longText('preferences');
            $table->timestamps();
            $table->unique(['school_id', 'user_id']);
        });
        $first = School::factory()->create(['status' => 'active']);
        $second = School::factory()->create(['status' => 'active']);
        $user = User::factory()->create()->refresh();
        $other = User::factory()->create()->refresh();
        foreach ([$first, $second] as $school) {
            $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $user->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'teacher', 'granted_at' => now()]);
        }
        $url = "/api/v1/catalog/schools/{$first->uuid}/assets";
        $image = UploadedFile::fake()->image('background.png', 80, 80);
        $id = $this->actingAs($user)->postJson("$url/background", ['image' => $image])->assertCreated()->json('data.id');
        $this->get("$url/$id")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get("/api/v1/catalog/schools/{$second->uuid}/assets/$id")->assertNotFound();
        $firstPrefs = "/api/v1/catalog/schools/{$first->uuid}/dashboard-preferences";
        $secondPrefs = "/api/v1/catalog/schools/{$second->uuid}/dashboard-preferences";
        $payload = $this->getJson($firstPrefs)->json('data');
        $payload['appearance']['background_mode'] = 'custom';
        $payload['appearance']['background_asset_id'] = $id;
        $this->putJson($firstPrefs, $payload)->assertOk();
        $this->putJson($secondPrefs, $payload)->assertUnprocessable();
        $this->postJson("$url/background", ['image' => UploadedFile::fake()->create('invalid.txt', 1, 'text/plain')])->assertUnprocessable();
        $this->postJson("$url/other", ['image' => UploadedFile::fake()->image('valid.png', 10, 10)])->assertNotFound();
        $this->actingAs($other)->get("$url/$id")->assertForbidden();
        $otherMembership = DB::table('school_memberships')->insertGetId(['school_id' => $first->id, 'user_id' => $other->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $otherMembership, 'role_key' => 'teacher', 'granted_at' => now()]);
        $this->get("$url/$id")->assertNotFound();
        self::assertStringContainsString('school-assets/'.$first->uuid.'/', DB::table('user_console_assets')->where('id', $id)->value('storage_path'));
    }
}
