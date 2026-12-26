<?php

namespace Tests\Feature;

use App\Models\UserConsoleAsset;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\CatalogTestCase;

class ConsoleAssetsTest extends CatalogTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_a_platform_superadmin_can_upload_and_stream_a_private_avatar(): void
    {
        $admin = $this->platformAdmin();

        $response = $this->actingAs($admin)
            ->post('/api/v1/catalog/me/console-assets/avatar', [
                'image' => UploadedFile::fake()->image('avatar.png', 640, 640),
            ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.purpose', 'avatar')
            ->assertJsonPath('data.content_type', 'image/png')
            ->assertJsonPath('data.width', 640)
            ->assertJsonPath('data.height', 640);

        $asset = UserConsoleAsset::query()->sole();

        self::assertSame($admin->id, $asset->user_id);
        Storage::disk('local')->assertExists($asset->storage_path);

        $this->actingAs($admin)
            ->get('/api/v1/catalog/me/console-assets/'.$asset->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_console_asset_cannot_exceed_the_safe_pixel_dimension(): void
    {
        $admin = $this->platformAdmin();

        $this->actingAs($admin)
            ->post('/api/v1/catalog/me/console-assets/background', [
                'image' => UploadedFile::fake()->image('too-wide.png', 4097, 64),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image')
            ->assertJsonPath('errors.image.0', 'La imagen no puede superar 4096 píxeles de ancho ni de alto.');
    }

    public function test_a_console_asset_cannot_be_read_or_deleted_by_another_superadmin(): void
    {
        $owner = $this->platformAdmin();
        $other = $this->platformAdmin();
        $asset = UserConsoleAsset::query()->forceCreate([
            'user_id' => $owner->id,
            'purpose' => 'background',
            'storage_disk' => 'local',
            'storage_path' => 'console-assets/owner/background/opaque.png',
            'content_type' => 'image/png',
            'byte_size' => 128,
            'sha256' => str_repeat('a', 64),
            'width' => 64,
            'height' => 64,
        ]);
        Storage::disk('local')->put($asset->storage_path, 'private-image');

        $this->actingAs($other)
            ->get('/api/v1/catalog/me/console-assets/'.$asset->id)
            ->assertNotFound();

        $this->actingAs($other)
            ->deleteJson('/api/v1/catalog/me/console-assets/'.$asset->id)
            ->assertNotFound();

        Storage::disk('local')->assertExists($asset->storage_path);
        $this->assertDatabaseHas('user_console_assets', ['id' => $asset->id, 'deleted_at' => null]);
    }

    public function test_an_uploaded_asset_can_only_be_referenced_by_its_owner_and_matching_purpose(): void
    {
        $owner = $this->platformAdmin();
        $other = $this->platformAdmin();
        $background = UserConsoleAsset::query()->forceCreate([
            'user_id' => $owner->id,
            'purpose' => 'background',
            'storage_disk' => 'local',
            'storage_path' => 'console-assets/owner/background/owned.png',
            'content_type' => 'image/png',
            'byte_size' => 128,
            'sha256' => str_repeat('b', 64),
            'width' => 64,
            'height' => 64,
        ]);

        $payload = $this->preferencesPayload();
        $payload['appearance']['background_mode'] = 'custom';
        $payload['appearance']['background_asset_id'] = $background->id;

        $this->actingAs($other)
            ->putJson('/api/v1/catalog/me/dashboard-preferences', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('appearance.background_asset_id');

        $payload['profile']['mode'] = 'custom';
        $payload['profile']['avatar_asset_id'] = $background->id;

        $this->actingAs($owner)
            ->putJson('/api/v1/catalog/me/dashboard-preferences', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('profile.avatar_asset_id');
    }

    public function test_a_platform_superadmin_can_delete_their_private_asset(): void
    {
        $admin = $this->platformAdmin();
        $asset = UserConsoleAsset::query()->forceCreate([
            'user_id' => $admin->id,
            'purpose' => 'avatar',
            'storage_disk' => 'local',
            'storage_path' => 'console-assets/admin/avatar/remove.png',
            'content_type' => 'image/png',
            'byte_size' => 128,
            'sha256' => str_repeat('c', 64),
            'width' => 64,
            'height' => 64,
        ]);
        Storage::disk('local')->put($asset->storage_path, 'private-image');

        $this->actingAs($admin)
            ->deleteJson('/api/v1/catalog/me/console-assets/'.$asset->id)
            ->assertOk()
            ->assertJsonPath('message', 'Imagen eliminada.');

        Storage::disk('local')->assertMissing($asset->storage_path);
        $this->assertDatabaseMissing('user_console_assets', ['id' => $asset->id, 'deleted_at' => null]);
    }

    /**
     * @return array<string, mixed>
     */
    private function preferencesPayload(): array
    {
        return [
            'schema_version' => 2,
            'widgets' => ['enabled' => ['analog_clock'], 'placements' => []],
            'notes' => [
                'notes' => [[
                    'id' => 'note-default',
                    'content' => '',
                    'color' => 'yellow',
                    'grid_column' => null,
                    'grid_row' => null,
                ]],
                'active_id' => 'note-default',
                'stacked' => false,
            ],
            'appearance' => [
                'theme' => 'system',
                'effects' => 'automatic',
                'font_scale' => 'normal',
                'background_mode' => 'default',
                'background_asset_id' => null,
                'background_uses_light_text' => false,
            ],
            'profile' => [
                'mode' => 'generated',
                'avatar_asset_id' => null,
                'generated_color' => '2f91ff',
                'generated_face' => 'default',
            ],
        ];
    }
}
