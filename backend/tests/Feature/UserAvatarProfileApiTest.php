<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserConsoleAsset;
use Illuminate\Support\Facades\DB;
use Tests\CatalogTestCase;

class UserAvatarProfileApiTest extends CatalogTestCase
{
    public function test_a_platform_superadmin_receives_the_mateo_preset_by_default(): void
    {
        $admin = $this->platformAdmin();

        $this->actingAs($admin)
            ->getJson('/api/v1/catalog/me/avatar-profile')
            ->assertOk()
            ->assertJsonPath('data.kind', 'preset')
            ->assertJsonPath('data.preset_key', 'mateo')
            ->assertJsonPath('data.console_asset_id', null)
            ->assertJsonPath('data.presets.0', 'mateo');

        $this->assertDatabaseHas('user_avatar_profiles', [
            'user_id' => $admin->id,
            'kind' => 'preset',
            'preset_key' => 'mateo',
        ]);
    }

    public function test_a_platform_superadmin_can_select_an_owned_avatar_asset(): void
    {
        $admin = $this->platformAdmin();
        $avatar = UserConsoleAsset::query()->forceCreate([
            'user_id' => $admin->id,
            'purpose' => 'avatar',
            'storage_disk' => 'local',
            'storage_path' => 'console-assets/admin/avatar/profile.png',
            'content_type' => 'image/png',
            'byte_size' => 128,
            'sha256' => str_repeat('a', 64),
            'width' => 64,
            'height' => 64,
        ]);

        $this->actingAs($admin)
            ->putJson('/api/v1/catalog/me/avatar-profile', [
                'kind' => 'uploaded',
                'preset_key' => null,
                'console_asset_id' => $avatar->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.kind', 'uploaded')
            ->assertJsonPath('data.console_asset_id', $avatar->id)
            ->assertJsonPath('data.preset_key', null);

        $this->assertDatabaseHas('user_avatar_profiles', [
            'user_id' => $admin->id,
            'kind' => 'uploaded',
            'console_asset_id' => $avatar->id,
        ]);
        $this->assertDatabaseHas('audit_events', ['action' => 'user.avatar_profile_changed']);
    }

    public function test_a_legacy_glyphs_avatar_is_safely_reset_to_the_mateo_preset(): void
    {
        $admin = $this->platformAdmin();
        DB::table('user_avatar_profiles')->insert([
            'user_id' => $admin->id,
            'kind' => 'dicebear',
            'preset_key' => 'v7GdKm4p_X9zQ2aB',
            'console_asset_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson('/api/v1/catalog/me/avatar-profile')
            ->assertOk()
            ->assertJsonPath('data.kind', 'preset')
            ->assertJsonPath('data.preset_key', 'mateo')
            ->assertJsonPath('data.console_asset_id', null);

        $this->assertDatabaseHas('user_avatar_profiles', [
            'user_id' => $admin->id,
            'kind' => 'preset',
            'preset_key' => 'mateo',
        ]);
    }

    public function test_an_unknown_avatar_kind_is_rejected(): void
    {
        $admin = $this->platformAdmin();

        $this->actingAs($admin)
            ->putJson('/api/v1/catalog/me/avatar-profile', [
                'kind' => 'dicebear',
                'preset_key' => 'nombre visible',
                'console_asset_id' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['kind']);
    }

    public function test_an_avatar_asset_from_another_user_is_rejected(): void
    {
        $owner = $this->platformAdmin();
        $other = $this->platformAdmin();
        $avatar = UserConsoleAsset::query()->forceCreate([
            'user_id' => $owner->id,
            'purpose' => 'avatar',
            'storage_disk' => 'local',
            'storage_path' => 'console-assets/owner/avatar/private.png',
            'content_type' => 'image/png',
            'byte_size' => 128,
            'sha256' => str_repeat('b', 64),
            'width' => 64,
            'height' => 64,
        ]);

        $this->actingAs($other)
            ->putJson('/api/v1/catalog/me/avatar-profile', [
                'kind' => 'uploaded',
                'preset_key' => null,
                'console_asset_id' => $avatar->id,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'La imagen seleccionada no está disponible para esta cuenta.');
    }

    public function test_an_existing_dashboard_avatar_is_adopted_once_without_moving_files(): void
    {
        $admin = $this->platformAdmin();
        $avatar = UserConsoleAsset::query()->forceCreate([
            'user_id' => $admin->id,
            'purpose' => 'avatar',
            'storage_disk' => 'local',
            'storage_path' => 'console-assets/admin/avatar/legacy.png',
            'content_type' => 'image/png',
            'byte_size' => 128,
            'sha256' => str_repeat('c', 64),
            'width' => 64,
            'height' => 64,
        ]);
        DB::table('user_dashboard_preferences')->insert([
            'user_id' => $admin->id,
            'schema_version' => 2,
            'preferences' => json_encode(['profile' => [
                'mode' => 'custom',
                'avatar_asset_id' => $avatar->id,
            ]], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson('/api/v1/catalog/me/avatar-profile')
            ->assertOk()
            ->assertJsonPath('data.kind', 'uploaded')
            ->assertJsonPath('data.console_asset_id', $avatar->id);
    }

    public function test_avatar_profile_endpoints_require_a_platform_superadmin(): void
    {
        $this->getJson('/api/v1/catalog/me/avatar-profile')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user)
            ->getJson('/api/v1/catalog/me/avatar-profile')
            ->assertForbidden();
    }
}
