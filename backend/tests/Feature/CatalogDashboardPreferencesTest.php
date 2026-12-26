<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\CatalogTestCase;

class CatalogDashboardPreferencesTest extends CatalogTestCase
{
    public function test_dashboard_preferences_require_a_platform_superadmin(): void
    {
        $this->getJson('/api/v1/catalog/me/dashboard-preferences')->assertUnauthorized();

        $this->actingAs($this->platformAdmin())
            ->getJson('/api/v1/catalog/me/dashboard-preferences')
            ->assertOk()
            ->assertJsonPath('data.schema_version', 2)
            ->assertJsonPath('data.widgets.enabled.0', 'analog_clock')
            ->assertJsonPath('data.notes.notes.0.id', 'note-default')
            ->assertJsonPath('data.appearance.theme', 'system')
            ->assertJsonPath('data.profile.mode', 'generated');
    }

    public function test_a_superadmin_can_persist_only_their_own_dashboard_preferences(): void
    {
        $first = $this->platformAdmin();
        $second = $this->platformAdmin();

        $payload = [
            'schema_version' => 1,
            'widgets' => [
                'enabled' => ['analog_clock', 'notes'],
                'placements' => [
                    'analog_clock' => ['column' => 1, 'row' => 2, 'column_span' => 1, 'row_span' => 1],
                    'notes' => ['column' => 0, 'row' => 3, 'column_span' => 2, 'row_span' => 2],
                ],
            ],
            'notes' => [
                'notes' => [[
                    'id' => 'note-central-1',
                    'content' => 'Preparar alta del colegio de prueba.',
                    'color' => 'blue',
                    'grid_column' => 2,
                    'grid_row' => 4,
                ]],
                'active_id' => 'note-central-1',
                'stacked' => false,
            ],
            'appearance' => [
                'theme' => 'dark',
                'effects' => 'reduced',
                'font_scale' => 'large',
                'background_mode' => 'default',
                'background_asset_id' => null,
                'background_uses_light_text' => false,
            ],
            'profile' => [
                'mode' => 'generated',
                'avatar_asset_id' => null,
                'generated_color' => '2f91ff',
                'generated_face' => 'smile',
            ],
        ];

        $this->actingAs($first)
            ->putJson('/api/v1/catalog/me/dashboard-preferences', $payload)
            ->assertOk()
            ->assertJsonPath('data.schema_version', 2)
            ->assertJsonPath('data.widgets.placements.notes.row_span', 2)
            ->assertJsonPath('data.notes.notes.0.content', 'Preparar alta del colegio de prueba.')
            ->assertJsonPath('data.appearance.theme', 'dark')
            ->assertJsonPath('data.profile.generated_face', 'smile');

        $this->actingAs($second)
            ->getJson('/api/v1/catalog/me/dashboard-preferences')
            ->assertOk()
            ->assertJsonPath('data.schema_version', 2)
            ->assertJsonPath('data.widgets.enabled.0', 'analog_clock')
            ->assertJsonPath('data.notes.notes.0.id', 'note-default')
            ->assertJsonPath('data.appearance.theme', 'system');

        $this->assertDatabaseCount('user_dashboard_preferences', 1);
        self::assertSame($first->id, DB::table('user_dashboard_preferences')->value('user_id'));
    }

    public function test_the_console_default_snapshot_is_a_valid_version_two_payload(): void
    {
        $admin = $this->platformAdmin();

        // This mirrors the first save produced by Kotlin/Wasm when a person
        // enables the digital-clock widget before moving anything on the grid.
        // Keeping this contract explicit prevents the fresh console from being
        // rejected by a stricter backend validation rule.
        $payload = [
            'schema_version' => 2,
            'widgets' => [
                'enabled' => ['analog_clock', 'digital_clock'],
                'placements' => [],
            ],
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

        $this->actingAs($admin)
            ->putJson('/api/v1/catalog/me/dashboard-preferences', $payload)
            ->assertOk()
            ->assertJsonPath('data.widgets.enabled.1', 'digital_clock')
            ->assertJsonPath('data.notes.notes.0.content', '')
            ->assertJsonPath('data.appearance.theme', 'system');
    }

    public function test_dashboard_preferences_reject_unknown_or_inconsistent_values(): void
    {
        $admin = $this->platformAdmin();

        $this->actingAs($admin)
            ->putJson('/api/v1/catalog/me/dashboard-preferences', [
                'schema_version' => 1,
                'widgets' => ['enabled' => ['unknown_widget'], 'placements' => []],
                'notes' => [
                    'notes' => [[
                        'id' => 'duplicated',
                        'content' => '',
                        'color' => 'yellow',
                        'grid_column' => null,
                        'grid_row' => null,
                    ], [
                        'id' => 'duplicated',
                        'content' => '',
                        'color' => 'yellow',
                        'grid_column' => null,
                        'grid_row' => null,
                    ]],
                    'active_id' => 'missing',
                    'stacked' => false,
                ],
                'not_allowed' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['widgets.enabled.0', 'notes.notes', 'notes.active_id', 'not_allowed']);

        $this->assertDatabaseCount('user_dashboard_preferences', 0);
    }

    public function test_a_version_one_client_keeps_existing_console_appearance_during_transition(): void
    {
        $admin = $this->platformAdmin();

        DB::table('user_dashboard_preferences')->insert([
            'user_id' => $admin->id,
            'schema_version' => 1,
            'preferences' => json_encode([
                'widgets' => ['enabled' => ['analog_clock'], 'placements' => []],
                'notes' => [
                    'notes' => [[
                        'id' => 'note-existing',
                        'content' => 'Persistir tema.',
                        'color' => 'yellow',
                        'grid_column' => null,
                        'grid_row' => null,
                    ]],
                    'active_id' => 'note-existing',
                    'stacked' => false,
                ],
                'appearance' => [
                    'theme' => 'dark',
                    'effects' => 'full',
                    'font_scale' => 'large',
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
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->putJson('/api/v1/catalog/me/dashboard-preferences', [
                'schema_version' => 1,
                'widgets' => ['enabled' => ['notes'], 'placements' => []],
                'notes' => [
                    'notes' => [[
                        'id' => 'note-next',
                        'content' => 'Actualizar widget.',
                        'color' => 'blue',
                        'grid_column' => null,
                        'grid_row' => null,
                    ]],
                    'active_id' => 'note-next',
                    'stacked' => false,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.schema_version', 2)
            ->assertJsonPath('data.appearance.theme', 'dark')
            ->assertJsonPath('data.profile.generated_face', 'default');
    }
}
