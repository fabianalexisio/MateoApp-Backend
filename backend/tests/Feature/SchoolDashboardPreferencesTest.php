<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\CatalogTestCase;

class SchoolDashboardPreferencesTest extends CatalogTestCase
{
    public function test_guardian_cannot_change_background_but_can_update_other_preferences(): void
    {
        (require database_path('migrations/2026_11_09_182751_create_school_user_dashboard_preferences_table.php'))->up();
        $school = School::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['status' => 'active']);
        $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $user->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'guardian', 'granted_at' => now()]);
        $url = "/api/v1/catalog/schools/{$school->uuid}/dashboard-preferences";
        $this->actingAs($user)->getJson('/api/v1/catalog/me/schools')->assertJsonPath('data.0.can_customize_background', false)->assertJsonPath('data.0.is_guardian', true);
        $payload = $this->getJson($url)->json('data');
        $payload['appearance']['theme'] = 'dark';
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('data.appearance.theme', 'dark');
        $payload['appearance']['background_uses_light_text'] = ! $payload['appearance']['background_uses_light_text'];
        $this->putJson($url, $payload)->assertForbidden();
        $image = new UploadedFile(base_path('resources/mail-assets/logo-mateo.png'), 'image.png', 'image/png', null, true);
        $this->post("/api/v1/catalog/schools/{$school->uuid}/assets/background", ['image' => $image])->assertForbidden();
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'teacher', 'granted_at' => now()]);
        $this->getJson('/api/v1/catalog/me/schools')->assertJsonPath('data.0.can_customize_background', true)->assertJsonPath('data.0.is_guardian', true);
    }

    public function test_preferences_are_encrypted_and_isolated_by_user_and_school(): void
    {
        $migration = require database_path('migrations/2026_11_09_182751_create_school_user_dashboard_preferences_table.php');
        $migration->up();
        $first = School::factory()->create(['status' => 'active']);
        $second = School::factory()->create(['status' => 'active']);
        $user = User::factory()->create()->refresh();
        $other = User::factory()->create()->refresh();
        foreach ([$first, $second] as $school) {
            $id = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $user->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('school_membership_roles')->insert(['membership_id' => $id, 'role_key' => 'school_admin', 'granted_at' => now()]);
        }
        $url = "/api/v1/catalog/schools/{$first->uuid}/dashboard-preferences";
        $otherUrl = "/api/v1/catalog/schools/{$second->uuid}/dashboard-preferences";
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($user)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $payload = $this->getJson($url)->json('data');
        $payload['notes']['notes'][0]['content'] = 'nota privada';
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('data.notes.notes.0.content', 'nota privada');
        $custom = $payload;
        $custom['appearance']['background_mode'] = 'custom';
        $this->putJson($url, $custom)->assertUnprocessable();
        self::assertStringNotContainsString('nota privada', DB::table('school_user_dashboard_preferences')->value('preferences'));
        $this->getJson($otherUrl)->assertOk()->assertJsonPath('data.notes.notes.0.content', '');
        $this->actingAs($other)->getJson($url)->assertForbidden();
        $this->putJson($url, $payload)->assertForbidden();
        DB::table('school_membership_roles')->where('role_key', 'school_admin')->update(['role_key' => 'teacher']);
        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath('data.notes.notes.0.content', 'nota privada');
        DB::table('school_memberships')->where('user_id', $user->id)->update(['status' => 'suspended']);
        $this->actingAs($user)->getJson($url)->assertForbidden();
    }
}
